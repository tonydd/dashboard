<?php

namespace App\Tests\Service;

use App\Service\TurnCredentialService;
use PHPUnit\Framework\TestCase;

final class TurnCredentialServiceTest extends TestCase
{
    public function testDisabledWithoutSecretOrUrls(): void
    {
        self::assertSame([], (new TurnCredentialService('', 'turn:turn.example.fr:3478'))->iceServers());
        self::assertSame([], (new TurnCredentialService('secret', '  '))->iceServers());
    }

    public function testCredentialMatchesTheCoturnAuthSecretAlgorithm(): void
    {
        $service = new TurnCredentialService('s3cr3t', 'turn:turn.example.fr:3478?transport=udp, turns:turn.example.fr:5349', 600);

        $iceServers = $service->iceServers('viewer');

        self::assertCount(1, $iceServers);
        $server = $iceServers[0];
        self::assertSame(['turn:turn.example.fr:3478?transport=udp', 'turns:turn.example.fr:5349'], $server['urls']);
        self::assertMatchesRegularExpression('/^\d+:viewer$/', $server['username']);

        [$expiresAt] = explode(':', $server['username']);
        self::assertGreaterThanOrEqual(time() + 599, (int) $expiresAt);
        self::assertLessThanOrEqual(time() + 601, (int) $expiresAt);

        $expected = base64_encode(hash_hmac('sha1', $server['username'], 's3cr3t', true));
        self::assertSame($expected, $server['credential']);
    }

    public function testCredentialChangesWithTheUsername(): void
    {
        $service = new TurnCredentialService('s3cr3t', 'turn:turn.example.fr:3478');

        $first = $service->iceServers('publisher')[0];
        $second = $service->iceServers('viewer')[0];

        self::assertNotSame($first['credential'], $second['credential']);
    }
}
