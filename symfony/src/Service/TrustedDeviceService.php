<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Component\HttpFoundation\Cookie;

class TrustedDeviceService
{
    public const COOKIE_NAME = 'dashboard_trusted_device';
    public const COOKIE_TTL_SECONDS = 315360000; // 10 years
    public const LAST_USED_TOUCH_INTERVAL_SECONDS = 3600;
    private const MAX_NAME_LENGTH = 80;
    private const MAX_USER_AGENT_LENGTH = 200;

    public function __construct(
        private readonly KeyValueRepository $keyValues,
    ) {
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     username: string,
     *     tokenHash: string,
     *     createdAt: string,
     *     lastUsedAt: ?string,
     *     userAgent: ?string,
     * }>
     */
    public function list(): array
    {
        $raw = $this->keyValues->getValue(KeyValueKey::TrustedDevices);
        if (!is_array($raw)) {
            return [];
        }

        $devices = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = $entry['id'] ?? null;
            $name = $entry['name'] ?? null;
            $username = $entry['username'] ?? null;
            $tokenHash = $entry['tokenHash'] ?? null;
            $createdAt = $entry['createdAt'] ?? null;
            if (
                !is_string($id) || $id === ''
                || !is_string($name) || $name === ''
                || !is_string($username) || $username === ''
                || !is_string($tokenHash) || $tokenHash === ''
                || !is_string($createdAt) || $createdAt === ''
            ) {
                continue;
            }

            $devices[] = [
                'id' => $id,
                'name' => $name,
                'username' => $username,
                'tokenHash' => $tokenHash,
                'createdAt' => $createdAt,
                'lastUsedAt' => is_string($entry['lastUsedAt'] ?? null) ? $entry['lastUsedAt'] : null,
                'userAgent' => is_string($entry['userAgent'] ?? null) ? $entry['userAgent'] : null,
            ];
        }

        return $devices;
    }

    /**
     * @return array{
     *     device: array{
     *         id: string,
     *         name: string,
     *         username: string,
     *         tokenHash: string,
     *         createdAt: string,
     *         lastUsedAt: ?string,
     *         userAgent: ?string,
     *     },
     *     token: string,
     * }
     */
    public function register(string $username, ?string $name = null, ?string $userAgent = null): array
    {
        $rawToken = bin2hex(random_bytes(32));
        $now = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);

        $device = [
            'id' => bin2hex(random_bytes(8)),
            'name' => self::normalizeName($name),
            'username' => $username,
            'tokenHash' => hash('sha256', $rawToken),
            'createdAt' => $now,
            'lastUsedAt' => $now,
            'userAgent' => self::normalizeUserAgent($userAgent),
        ];

        $devices = $this->list();
        array_unshift($devices, $device);
        $this->keyValues->setValue(KeyValueKey::TrustedDevices, $devices);

        return [
            'device' => $device,
            'token' => $rawToken,
        ];
    }

    /**
     * @return ?array{
     *     id: string,
     *     name: string,
     *     username: string,
     *     tokenHash: string,
     *     createdAt: string,
     *     lastUsedAt: ?string,
     *     userAgent: ?string,
     * }
     */
    public function authenticateToken(string $rawToken): ?array
    {
        if ($rawToken === '') {
            return null;
        }

        $candidateHash = hash('sha256', $rawToken);
        $devices = $this->list();
        $matchedIndex = null;

        foreach ($devices as $index => $device) {
            if (hash_equals($device['tokenHash'], $candidateHash)) {
                $matchedIndex = $index;
                break;
            }
        }

        if ($matchedIndex === null) {
            return null;
        }

        $device = $devices[$matchedIndex];
        if ($this->shouldTouchLastUsed($device['lastUsedAt'])) {
            $device['lastUsedAt'] = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
            $devices[$matchedIndex] = $device;
            $this->keyValues->setValue(KeyValueKey::TrustedDevices, $devices);
        }

        return $device;
    }

    public function findByToken(string $rawToken): ?array
    {
        if ($rawToken === '') {
            return null;
        }

        $candidateHash = hash('sha256', $rawToken);
        foreach ($this->list() as $device) {
            if (hash_equals($device['tokenHash'], $candidateHash)) {
                return $device;
            }
        }

        return null;
    }

    public function revoke(string $id): bool
    {
        $devices = $this->list();
        $filtered = array_values(array_filter(
            $devices,
            static fn (array $device): bool => $device['id'] !== $id
        ));

        if (count($filtered) === count($devices)) {
            return false;
        }

        $this->keyValues->setValue(KeyValueKey::TrustedDevices, $filtered);

        return true;
    }

    public function revokeByToken(string $rawToken): bool
    {
        if ($rawToken === '') {
            return false;
        }

        $candidateHash = hash('sha256', $rawToken);
        $devices = $this->list();
        $filtered = array_values(array_filter(
            $devices,
            static fn (array $device): bool => !hash_equals($device['tokenHash'], $candidateHash)
        ));

        if (count($filtered) === count($devices)) {
            return false;
        }

        $this->keyValues->setValue(KeyValueKey::TrustedDevices, $filtered);

        return true;
    }

    public function createCookie(string $rawToken, ?bool $secure = null): Cookie
    {
        return Cookie::create(
            name: self::COOKIE_NAME,
            value: $rawToken,
            expire: time() + self::COOKIE_TTL_SECONDS,
            path: '/',
            domain: null,
            secure: $secure,
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    public function createClearCookie(?bool $secure = null): Cookie
    {
        return Cookie::create(
            name: self::COOKIE_NAME,
            value: '',
            expire: 1,
            path: '/',
            domain: null,
            secure: $secure,
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    private function shouldTouchLastUsed(?string $lastUsedAt): bool
    {
        if ($lastUsedAt === null) {
            return true;
        }

        $parsed = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $lastUsedAt);
        if ($parsed === false) {
            return true;
        }

        return (time() - $parsed->getTimestamp()) >= self::LAST_USED_TOUCH_INTERVAL_SECONDS;
    }

    private static function normalizeName(?string $name): string
    {
        $trimmed = trim((string) $name);
        if ($trimmed === '') {
            return 'Appareil de confiance';
        }

        return mb_substr($trimmed, 0, self::MAX_NAME_LENGTH);
    }

    private static function normalizeUserAgent(?string $userAgent): ?string
    {
        $trimmed = trim((string) $userAgent);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, self::MAX_USER_AGENT_LENGTH);
    }
}
