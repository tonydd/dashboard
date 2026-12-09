<?php

namespace App\Service;

/**
 * Produces ephemeral TURN credentials for the camera WebRTC peers.
 *
 * coturn is configured with `--use-auth-secret`: the username embeds the expiry
 * timestamp and the password is `base64(HMAC-SHA1(secret, username))`. The
 * signaling server only relays SDP, so without TURN two peers behind symmetric
 * NATs never connect.
 */
final class TurnCredentialService
{
    private const DEFAULT_TTL_SECONDS = 3600;

    public function __construct(
        private readonly string $secret,
        private readonly string $urls,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {
    }

    public function enabled(): bool
    {
        return $this->secret !== '' && $this->urlList() !== [];
    }

    /**
     * @return list<array{urls: list<string>, username: string, credential: string}>
     */
    public function iceServers(?string $identity = null): array
    {
        if (!$this->enabled()) {
            return [];
        }

        $expiresAt = time() + max(60, $this->ttlSeconds);
        // "timestamp:user" is the TURN REST API username format coturn expects.
        $username = sprintf('%d:%s', $expiresAt, $identity ?? 'watchdog');
        $credential = base64_encode(hash_hmac('sha1', $username, $this->secret, true));

        return [[
            'urls' => $this->urlList(),
            'username' => $username,
            'credential' => $credential,
        ]];
    }

    /** @return list<string> */
    private function urlList(): array
    {
        $urls = array_filter(array_map('trim', explode(',', $this->urls)), static fn (string $url): bool => $url !== '');

        return array_values($urls);
    }
}
