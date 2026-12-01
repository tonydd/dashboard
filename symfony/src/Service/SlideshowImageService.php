<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Image aléatoire affichée par le diaporama /slideshow, récupérée côté
 * serveur et mise en cache dans Valkey pendant 24 h pour ne solliciter
 * le service distant qu'une fois par jour.
 */
final readonly class SlideshowImageService
{
    public const CACHE_KEY = 'slideshow_image';
    public const TTL_SECONDS = 86400;
    public const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private string $slideshowImageUrl,
        private string $backgroundToken,
    ) {
    }

    /**
     * @return array{data: string, mimeType: string}|null raw image bytes
     *         and their mime type, or null when nothing could be fetched.
     */
    public function get(): ?array
    {
        try {
            return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
                $item->expiresAfter(self::TTL_SECONDS);
                $image = $this->fetch();
                if ($image === null) {
                    // Never cache a failed fetch so the next request retries.
                    throw new \RuntimeException('Slideshow image is unavailable.');
                }

                return $image;
            });
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function fetch(): ?array
    {
        if ($this->slideshowImageUrl === '') {
            $this->logger->warning('The slideshow image URL is not configured.');

            return null;
        }

        $query = $this->backgroundToken !== '' ? ['token' => $this->backgroundToken] : [];
        try {
            $response = $this->httpClient->request('GET', $this->slideshowImageUrl, [
                'query' => $query,
                'timeout' => 15,
                'max_duration' => 20,
            ]);
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                $this->logger->warning('The slideshow image service returned an unsuccessful status.', ['status' => $response->getStatusCode()]);

                return null;
            }

            $mimeType = strtolower(trim(explode(';', (string) ($response->getHeaders()['content-type'][0] ?? ''))[0]));
            if (!in_array($mimeType, TabletBackgroundService::ALLOWED_MIME_TYPES, true)) {
                $this->logger->warning('The slideshow image service returned an unsupported content type.', ['contentType' => $mimeType]);

                return null;
            }

            $content = $response->getContent();
            if ($content === '' || strlen($content) > self::MAX_IMAGE_BYTES) {
                $this->logger->warning('The slideshow image is empty or too large.', ['bytes' => strlen($content)]);

                return null;
            }

            return ['data' => $content, 'mimeType' => $mimeType];
        } catch (ExceptionInterface $exception) {
            $this->logger->warning('The slideshow image could not be fetched.', ['exception' => $exception]);

            return null;
        }
    }
}
