<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

final readonly class DashboardSettingsService
{
    public const DEFAULT_SLIDESHOW_RETURN_SECONDS = 900;
    public const DEFAULT_SLIDESHOW_DURATION_SECONDS = 1200;
    public const MIN_SLIDESHOW_SECONDS = 60;
    public const MAX_SLIDESHOW_SECONDS = 86400;

    public function __construct(private KeyValueRepository $keyValues)
    {
    }

    /** Seconds after which /tablet switches to /slideshow. */
    public function slideshowReturnSeconds(): int
    {
        return $this->seconds(KeyValueKey::DashboardSlideshowReturnSeconds, self::DEFAULT_SLIDESHOW_RETURN_SECONDS);
    }

    public function setSlideshowReturnSeconds(int $seconds): void
    {
        $this->setSeconds(KeyValueKey::DashboardSlideshowReturnSeconds, $seconds);
    }

    /** Seconds after which /slideshow switches back to /tablet. */
    public function slideshowDurationSeconds(): int
    {
        return $this->seconds(KeyValueKey::DashboardSlideshowDurationSeconds, self::DEFAULT_SLIDESHOW_DURATION_SECONDS);
    }

    public function setSlideshowDurationSeconds(int $seconds): void
    {
        $this->setSeconds(KeyValueKey::DashboardSlideshowDurationSeconds, $seconds);
    }

    public static function validateSlideshowSeconds(mixed $value): ?int
    {
        if (!is_int($value)
            || $value < self::MIN_SLIDESHOW_SECONDS
            || $value > self::MAX_SLIDESHOW_SECONDS
        ) {
            return null;
        }

        return $value;
    }

    private function seconds(KeyValueKey $key, int $default): int
    {
        return self::validateSlideshowSeconds($this->keyValues->getValue($key)) ?? $default;
    }

    private function setSeconds(KeyValueKey $key, int $seconds): void
    {
        $validated = self::validateSlideshowSeconds($seconds);
        if ($validated === null) {
            throw new \InvalidArgumentException('Slideshow duration is outside the allowed range.');
        }

        $this->keyValues->setValue($key, $validated);
    }
}
