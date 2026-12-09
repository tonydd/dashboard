<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CameraEventControllerTest extends WebTestCase
{
    public function testAnonymousAccessIsForbidden(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/camera/events', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
    }

    public function testMissingCsrfReturnsForbidden(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-csrf-test'));

        $client->request('POST', '/api/camera/events', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
    }

    public function testInvalidJsonReturnsBadRequest(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-json-test'));

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: '{not json',
        );

        self::assertResponseStatusCodeSame(400);
    }

    public function testValidEventReturnsNoContent(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-ok-test'));
        $csrf = $this->csrfToken($client);

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $this->payload($this->uniqueCamera()),
        );

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $client->getResponse()->getContent());
    }

    public function testEmptyCameraReturns422(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-empty-test'));

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: $this->payload(''),
        );

        self::assertResponseStatusCodeSame(422);
    }

    public function testLongCameraNameReturns422(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-long-test'));

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: $this->payload(str_repeat('a', 61)),
        );

        self::assertResponseStatusCodeSame(422);
    }

    public function testFutureDetectedAtReturns422(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-future-test'));

        $payload = json_encode([
            'camera' => $this->uniqueCamera(),
            'detectedAt' => (new \DateTimeImmutable('+10 minutes'))->format(\DateTimeInterface::ATOM),
            'confidence' => 0.5,
        ]);

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: $payload,
        );

        self::assertResponseStatusCodeSame(422);
    }

    public function testConfidenceOutOfRangeReturns422(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-conf-test'));
        $csrf = $this->csrfToken($client);

        foreach ([1.1, -0.1] as $confidence) {
            $payload = json_encode([
                'camera' => $this->uniqueCamera(),
                'detectedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                'confidence' => $confidence,
            ]);

            $client->request(
                'POST',
                '/api/camera/events',
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
                content: $payload,
            );

            self::assertResponseStatusCodeSame(422);
        }
    }

    public function testUnknownKeyReturns422(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-key-test'));

        $payload = json_encode([
            'camera' => $this->uniqueCamera(),
            'detectedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'confidence' => 0.5,
            'unknown_key' => 'value',
        ]);

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: $payload,
        );

        self::assertResponseStatusCodeSame(422);
    }

    public function testEleventhEventReturns429(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-rate-test'));
        $csrf = $this->csrfToken($client);
        // A camera name unique to this run keeps the shared Valkey window clean.
        $payload = $this->payload($this->uniqueCamera());

        for ($i = 1; $i <= 10; $i++) {
            $client->request(
                'POST',
                '/api/camera/events',
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
                content: $payload,
            );
            self::assertResponseStatusCodeSame(204);
        }

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $payload,
        );
        self::assertResponseStatusCodeSame(429);
    }

    private function csrfToken($client): string
    {
        $client->request('GET', '/api/session');

        return json_decode($client->getResponse()->getContent(), true)['csrfToken'];
    }

    private function payload(string $camera): string
    {
        return json_encode([
            'camera' => $camera,
            'detectedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'confidence' => 0.5,
        ]);
    }

    private function uniqueCamera(): string
    {
        return 'test-'.bin2hex(random_bytes(6));
    }

    private function persistUser(string $username): DashboardUser
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        if (($existing = $repository->findOneBy(['username' => $username])) !== null) {
            return $existing;
        }
        $user = new DashboardUser($username);
        $user->setPassword('unused');
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
