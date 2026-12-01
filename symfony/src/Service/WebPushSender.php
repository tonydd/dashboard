<?php

namespace App\Service;

use App\Entity\NotificationOccurrence;
use App\Entity\PushDevice;
use Http\Client\HttpAsyncClient;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;

class WebPushSender
{
    private const TTL = 3600;

    private ?bool $configured = null;

    public function __construct(
        private readonly PushHttpClient $client,
        private readonly string $vapidPublicKey,
        #[\SensitiveParameter]
        private readonly string $vapidPrivateKey,
        private readonly string $vapidSubject,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->configured ??= $this->hasValidVapidConfiguration();
    }

    private function hasValidVapidConfiguration(): bool
    {
        if (preg_match('/[\x00-\x20\x7f]/', $this->vapidSubject)) {
            return false;
        }
        if (strncasecmp($this->vapidSubject, 'mailto:', 7) === 0) {
            if (filter_var(substr($this->vapidSubject, 7), FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
        } else {
            $url = parse_url($this->vapidSubject);
            if ($url === false || strtolower($url['scheme'] ?? '') !== 'https'
                || empty($url['host']) || isset($url['user']) || isset($url['pass'])
                || filter_var($this->vapidSubject, FILTER_VALIDATE_URL) === false) {
                return false;
            }
        }

        $public = self::decodeVapidKey($this->vapidPublicKey, 65);
        $private = self::decodeVapidKey($this->vapidPrivateKey, 32);
        $order = hex2bin('ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551');
        if ($public === null || $private === null || $public[0] !== "\x04"
            || $private === str_repeat("\0", 32) || strcmp($private, $order) >= 0) {
            return false;
        }

        try {
            // SEC1 private key without a public point: OpenSSL derives it from the scalar.
            $der = hex2bin('30310201010420').$private.hex2bin('a00a06082a8648ce3d030107');
            $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
            $key = @openssl_pkey_get_private($pem);
            $details = $key === false ? false : @openssl_pkey_get_details($key);
            if ($details === false || !isset($details['ec']['x'], $details['ec']['y'])) {
                return false;
            }
            $derived = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)
                .str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

            return hash_equals($derived, $public);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function decodeVapidKey(#[\SensitiveParameter] string $key, int $length): ?string
    {
        if (!preg_match('/\A(?:[A-Za-z0-9_-]+|[A-Za-z0-9+\/]+)={0,2}\z/', $key)) {
            return null;
        }
        $unpadded = rtrim(strtr($key, '-_', '+/'), '=');
        $padding = strlen($key) - strlen(rtrim($key, '='));
        if ($padding !== 0 && (strlen($key) % 4 !== 0 || $padding !== (4 - strlen($unpadded) % 4) % 4)) {
            return null;
        }
        $decoded = base64_decode($unpadded, true);

        return $decoded !== false && strlen($decoded) === $length
            && rtrim(base64_encode($decoded), '=') === $unpadded ? $decoded : null;
    }

    /** @return 'accepted'|'expired'|'temporary'|'failed' */
    public function send(PushDevice $device, NotificationOccurrence $occurrence): string
    {
        if (!$this->isConfigured()) {
            return 'failed';
        }

        try {
            $subscription = [
                'endpoint' => $device->getEndpoint(),
                'keys' => ['p256dh' => $device->getPublicKey(), 'auth' => $device->getAuthToken()],
            ];
            if (!PushDeviceService::validSubscription($subscription)
                || $device->getContentEncoding() !== 'aes128gcm'
                || $occurrence->getOccurrenceKey() === '' || $occurrence->getOccurrenceKey() === null || $occurrence->getTitle() === null
                || $occurrence->getMessage() === null || $occurrence->getUrl() === null) {
                return 'failed';
            }
            $payload = json_encode([
                'title' => $occurrence->getTitle(),
                'message' => $occurrence->getMessage(),
                'id' => $occurrence->getOccurrenceKey(),
                'url' => $occurrence->getUrl(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $factory = new Psr17Factory();
            // WebPush otherwise discovers an async client even for synchronous sends.
            $asyncClient = new class implements HttpAsyncClient {
                public function sendAsyncRequest(RequestInterface $request)
                {
                    throw new \LogicException('Asynchronous push is disabled.');
                }
            };
            $webPush = new WebPush(
                ['VAPID' => [
                    'subject' => $this->vapidSubject,
                    'publicKey' => $this->vapidPublicKey,
                    'privateKey' => $this->vapidPrivateKey,
                ]],
                [],
                $this->client,
                $factory,
                $factory,
                $asyncClient,
            );
            $report = $webPush->sendOneNotification(
                new Subscription($subscription['endpoint'], $subscription['keys']['p256dh'], $subscription['keys']['auth'], 'aes128gcm'),
                $payload,
                ['TTL' => self::TTL],
            );
            $status = $report->getResponse()?->getStatusCode();
            if ($status === null) {
                return 'temporary';
            }
            return match (true) {
                $status >= 200 && $status < 300 => 'accepted',
                $status === 404 || $status === 410 => 'expired',
                $status === 408 || $status === 429 || ($status >= 500 && $status < 600) => 'temporary',
                default => 'failed',
            };
        } catch (ClientExceptionInterface) {
            return 'temporary';
        } catch (\Throwable) {
            return 'failed';
        }
    }
}
