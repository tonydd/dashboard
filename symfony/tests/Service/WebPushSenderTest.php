<?php

namespace App\Tests\Service;

use App\Entity\NotificationOccurrence;
use App\Entity\PushDevice;
use App\Service\PushEndpointResolver;
use App\Service\PushHttpClient;
use App\Service\WebPushSender;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WebPushSenderTest extends TestCase
{
    private static array $vapid;
    private static \OpenSSLAsymmetricKey $deviceKey;
    private static string $devicePublicKey;
    private static string $auth;

    public static function setUpBeforeClass(): void
    {
        self::$vapid = VAPID::createVapidKeys();
        self::$deviceKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = openssl_pkey_get_details(self::$deviceKey)['ec'];
        self::$devicePublicKey = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        self::$auth = random_bytes(16);
    }

    public function testRealEncryptedPayloadUsesSecureClientAndBoundedTtl(): void
    {
        $requests = [];
        $transport = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse('', ['http_code' => 201]);
        });
        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->expects(self::exactly(2))->method('resolve')->with('fcm.googleapis.com')->willReturn('8.8.8.8');
        $sender = $this->sender(new PushHttpClient($resolver, $transport));
        $device = $this->device();
        $occurrence = $this->occurrence();

        self::assertTrue($sender->isConfigured());
        self::assertSame('accepted', $sender->send($device, $occurrence));
        self::assertSame('accepted', $sender->send($device, $occurrence));
        self::assertTrue($device->isActive());
        self::assertSame('https://fcm.googleapis.com/secret-endpoint', $device->getEndpoint());

        foreach (['3600', '3600'] as $i => $ttl) {
            [$method, $url, $options] = $requests[$i];
            self::assertSame('POST', $method);
            self::assertSame($device->getEndpoint(), $url);
            self::assertSame(['fcm.googleapis.com' => '8.8.8.8'], $options['resolve']);
            self::assertSame('', $options['proxy']);
            self::assertSame(0, $options['max_redirects']);
            self::assertTrue($options['verify_peer']);
            self::assertTrue($options['verify_host']);
            self::assertContains('TTL: '.$ttl, $options['headers']);
            self::assertContains('Content-Encoding: aes128gcm', $options['headers']);
            self::assertSame([
                'title' => 'Titre',
                'message' => 'Message é',
                'id' => 'stable-key',
                'url' => '/tablet',
            ], $this->decrypt($options['body']));
        }
    }

    public function testClassifiesHttpResponsesAndTransportFailures(): void
    {
        foreach ([
            200 => 'accepted',
            204 => 'accepted',
            302 => 'failed',
            400 => 'failed',
            401 => 'failed',
            404 => 'expired',
            408 => 'temporary',
            410 => 'expired',
            429 => 'temporary',
            500 => 'temporary',
            503 => 'temporary',
        ] as $status => $expected) {
            $resolver = $this->createMock(PushEndpointResolver::class);
            $resolver->method('resolve')->willReturn('8.8.8.8');
            $transport = new MockHttpClient(new MockResponse('secret response', ['http_code' => $status]));
            $device = $this->device();
            self::assertSame($expected, $this->sender(new PushHttpClient($resolver, $transport))->send($device, $this->occurrence()));
            self::assertTrue($device->isActive());
        }

        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->method('resolve')->willReturn('8.8.8.8');
        $transport = new MockHttpClient(static function (): never {
            throw new TransportException('secret endpoint and request');
        });
        $device = $this->device();
        self::assertSame('temporary', $this->sender(new PushHttpClient($resolver, $transport))->send($device, $this->occurrence()));
        self::assertTrue($device->isActive());

        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->method('resolve')->willReturn('127.0.0.1');
        $transport = new MockHttpClient();
        self::assertSame('temporary', $this->sender(new PushHttpClient($resolver, $transport))->send($device, $this->occurrence()));
        self::assertSame(0, $transport->getRequestsCount());
    }

    public function testMissingConfigurationAndInvalidDataFailWithoutSending(): void
    {
        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->expects(self::never())->method('resolve');
        $client = new PushHttpClient($resolver, new MockHttpClient());
        foreach ([['', 'private', 'subject'], ['public', ' ', 'subject'], ['public', 'private', '']] as $vapid) {
            $sender = new WebPushSender($client, ...$vapid);
            self::assertFalse($sender->isConfigured());
            self::assertSame('failed', $sender->send($this->device(), $this->occurrence()));
        }
        $sender = $this->sender($client);
        self::assertSame('failed', $sender->send($this->device()->setEndpoint('https://evil.example/secret'), $this->occurrence()));
        self::assertSame('failed', $sender->send($this->device()->setPublicKey('invalid'), $this->occurrence()));
        self::assertSame('failed', $sender->send($this->device()->setContentEncoding('aesgcm'), $this->occurrence()));
        self::assertSame('failed', $sender->send($this->device(), $this->occurrence()->setMessage("\xff")));
        self::assertSame('failed', $sender->send($this->device(), $this->occurrence()->setMessage(str_repeat('x', 5000))));
        self::assertSame('failed', $sender->send($this->device(), new NotificationOccurrence()));
        self::assertSame('failed', (new WebPushSender($client, 'bad', 'bad', 'mailto:test@example.com'))->send($this->device(), $this->occurrence()));
    }

    public function testVapidConfigurationValidatesSubjectKeysAndPairBeforeSending(): void
    {
        $resolver = $this->createMock(PushEndpointResolver::class);
        $resolver->expects(self::never())->method('resolve');
        $transport = new MockHttpClient();
        $client = new PushHttpClient($resolver, $transport);
        $public = self::$vapid['publicKey'];
        $private = self::$vapid['privateKey'];

        foreach (['mailto:test@example.com', 'https://example.com/contact', 'MAILTO:test@example.com', 'HTTPS://example.com/contact'] as $subject) {
            self::assertTrue((new WebPushSender($client, $public, $private, $subject))->isConfigured());
        }
        self::assertTrue((new WebPushSender($client, strtr($public, '-_', '+/').'=', strtr($private, '-_', '+/').'=', 'mailto:test@example.com'))->isConfigured());
        $otherPair = VAPID::createVapidKeys();
        foreach ([
            [$public, $private, ''],
            [$public, $private, 'mailto:not-an-email'],
            [$public, $private, 'mailto:test@example.com?subject=secret'],
            [$public, $private, 'http://example.com/contact'],
            [$public, $private, 'https://user:password@example.com/'],
            [$public, $private, "https://example.com/\n"],
            ['not-a-key', $private, 'mailto:test@example.com'],
            [$public, 'not-a-key', 'mailto:test@example.com'],
            [self::base64url(str_repeat("\0", 65)), $private, 'mailto:test@example.com'],
            [self::base64url("\x04".str_repeat("\0", 64)), $private, 'mailto:test@example.com'],
            [$public, self::base64url(str_repeat("\0", 32)), 'mailto:test@example.com'],
            [$public, self::base64url(str_repeat("\xff", 32)), 'mailto:test@example.com'],
            [$public, $otherPair['privateKey'], 'mailto:test@example.com'],
            [$public.'==', $private, 'mailto:test@example.com'],
        ] as $vapid) {
            $sender = new WebPushSender($client, ...$vapid);
            self::assertFalse($sender->isConfigured());
            self::assertSame('failed', $sender->send($this->device(), $this->occurrence()));
        }
        self::assertSame(0, $transport->getRequestsCount());
    }

    private function sender(PushHttpClient $client): WebPushSender
    {
        return new WebPushSender($client, self::$vapid['publicKey'], self::$vapid['privateKey'], 'mailto:test@example.com');
    }

    private function device(): PushDevice
    {
        return (new PushDevice())
            ->setEndpoint('https://fcm.googleapis.com/secret-endpoint')
            ->setPublicKey(self::base64url(self::$devicePublicKey))
            ->setAuthToken(self::base64url(self::$auth));
    }

    private function occurrence(): NotificationOccurrence
    {
        return (new NotificationOccurrence())->setOccurrenceKey('stable-key')->setTitle('Titre')->setMessage('Message é')->setUrl('/tablet');
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function decrypt(string $body): array
    {
        $salt = substr($body, 0, 16);
        $serverPublicKey = substr($body, 21, ord($body[20]));
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$serverPublicKey;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $sharedSecret = openssl_pkey_derive($pem, self::$deviceKey, 32);
        $ikm = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\0".self::$devicePublicKey.$serverPublicKey, self::$auth);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $encrypted = substr($body, 21 + strlen($serverPublicKey));
        $plaintext = openssl_decrypt(substr($encrypted, 0, -16), 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($encrypted, -16));
        self::assertNotFalse($plaintext);
        self::assertStringEndsWith("\x02", rtrim($plaintext, "\0"));

        return json_decode(substr(rtrim($plaintext, "\0"), 0, -1), true, flags: JSON_THROW_ON_ERROR);
    }
}
