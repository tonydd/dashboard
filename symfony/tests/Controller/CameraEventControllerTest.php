<?php

namespace App\Tests\Controller;

use App\Entity\CameraEvent;
use App\Entity\DashboardUser;
use App\Scheduler\Message\NotificationSweepMessage;
use App\Service\CameraMediaStorage;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Messenger\Stamp\DelayStamp;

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

    public function testValidEventTriggersAnImmediateNotificationSweep(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-sweep-test'));
        $csrf = $this->csrfToken($client);
        static::getContainer()->get('messenger.transport.async')->reset();

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $this->payload($this->uniqueCamera()),
        );

        self::assertResponseStatusCodeSame(204);
        $sent = static::getContainer()->get('messenger.transport.async')->getSent();
        // One sweep now, one a few seconds later so the second pass can send the
        // deliveries the first one created.
        self::assertCount(2, $sent);
        self::assertInstanceOf(NotificationSweepMessage::class, $sent[0]->getMessage());
        self::assertInstanceOf(NotificationSweepMessage::class, $sent[1]->getMessage());
        self::assertNull($sent[0]->last(DelayStamp::class));
        self::assertNotNull($sent[1]->last(DelayStamp::class));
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

    public function testSnapshotEventReturnsCreatedWithId(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-snapshot-test'));
        $csrf = $this->csrfToken($client);
        $camera = $this->uniqueCamera();

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $this->payload($camera, ['snapshot' => base64_encode($this->jpeg())]),
        );

        self::assertResponseStatusCodeSame(201);
        $body = json_decode($client->getResponse()->getContent(), true);
        self::assertIsInt($body['id']);
        self::assertTrue($body['snapshot']);

        $client->request('GET', '/api/camera/events/'.$body['id'].'/snapshot.jpg');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('image/jpeg', $client->getResponse()->headers->get('Content-Type'));
        self::assertSame($this->jpeg(), $this->bodyOf($client));
    }

    public function testSnapshotThatIsNotAJpegReturns422(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-badsnap-test'));

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: $this->payload($this->uniqueCamera(), ['snapshot' => base64_encode('not a jpeg')]),
        );

        self::assertResponseStatusCodeSame(422);
    }

    public function testClipUploadStoresTheClipAndServesIt(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-clip-test'));
        $csrf = $this->csrfToken($client);

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $this->payload($this->uniqueCamera(), ['snapshot' => base64_encode($this->jpeg())]),
        );
        $id = json_decode($client->getResponse()->getContent(), true)['id'];

        $client->request(
            'PUT',
            '/api/camera/events/'.$id.'/clip',
            server: [
                'CONTENT_TYPE' => 'video/mp4',
                'HTTP_X_CSRF_TOKEN' => $csrf,
                'HTTP_X_CLIP_DURATION_MS' => '10500',
            ],
            content: $this->mp4(),
        );

        self::assertResponseStatusCodeSame(204);
        $event = static::getContainer()->get('doctrine')->getRepository(\App\Entity\CameraEvent::class)->find($id);
        self::assertSame(10_500, $event->getClipDurationMs());
        self::assertSame(strlen($this->mp4()), $event->getClipBytes());

        $client->request('GET', '/api/camera/events/'.$id.'/clip.mp4');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('video/mp4', $client->getResponse()->headers->get('Content-Type'));
        self::assertSame($this->mp4(), $this->bodyOf($client));
    }

    public function testClipThatIsNotAnMp4Returns415(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-badclip-test'));
        $csrf = $this->csrfToken($client);

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $this->payload($this->uniqueCamera(), ['snapshot' => base64_encode($this->jpeg())]),
        );
        $id = json_decode($client->getResponse()->getContent(), true)['id'];

        $client->request(
            'PUT',
            '/api/camera/events/'.$id.'/clip',
            server: ['CONTENT_TYPE' => 'video/mp4', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: 'definitely not an mp4',
        );

        self::assertResponseStatusCodeSame(415);
    }

    public function testClipOfAnUnknownEventReturns404(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-missing-test'));

        $client->request(
            'PUT',
            '/api/camera/events/999999/clip',
            server: ['CONTENT_TYPE' => 'video/mp4', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: $this->mp4(),
        );

        self::assertResponseStatusCodeSame(404);
    }

    public function testSnapshotStoresItsByteSize(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-bytes-test'));

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client)],
            content: $this->payload($this->uniqueCamera(), ['snapshot' => base64_encode($this->jpeg())]),
        );
        self::assertResponseStatusCodeSame(201);
        $id = json_decode($client->getResponse()->getContent(), true)['id'];

        try {
            $event = $this->findEvent($id);
            self::assertNotNull($event);
            // L'octetmage sert au budget d'espace : il doit être le poids réel du JPEG décodé.
            self::assertSame(strlen($this->jpeg()), $event->getSnapshotBytes(), 'strlen du JPEG décodé, pas du base64.');
        } finally {
            $this->removeEvent($id);
        }
    }

    public function testClipUploadReturns507WhenTheVolumeIsNearlyFull(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->persistUser('camera-event-507-test'));

        // Le service est remplacé AVANT toute requête : une fois instancié par
        // le conteneur, il n'est plus remplaçable. Seuil à 0 % sur le vrai
        // dossier média : seul le garde-fou d'écriture réagit, les clichés
        // continuent d'être écrits au bon endroit.
        $mediaPath = (string) static::getContainer()->getParameter('cameraMediaPath');
        $realStorage = new CameraMediaStorage($mediaPath);
        static::getContainer()->set(CameraMediaStorage::class, new CameraMediaStorage($mediaPath, 0));

        $csrf = $this->csrfToken($client);

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $this->payload($this->uniqueCamera(), ['snapshot' => base64_encode($this->jpeg())]),
        );
        self::assertResponseStatusCodeSame(201);
        $id = json_decode($client->getResponse()->getContent(), true)['id'];
        $event = $this->findEvent($id);
        self::assertNotNull($event);

        try {
            $client->request(
                'PUT',
                '/api/camera/events/'.$id.'/clip',
                server: ['CONTENT_TYPE' => 'video/mp4', 'HTTP_X_CSRF_TOKEN' => $csrf],
                content: $this->mp4(),
            );

            self::assertResponseStatusCodeSame(507);
            self::assertStringContainsString('Espace de stockage média saturé.', (string) $client->getResponse()->getContent());
            self::assertFileDoesNotExist(
                $this->absoluteOf($realStorage, $realStorage->clipPath($event)),
                'Aucun fichier n’est écrit quand le volume est saturé.',
            );
            self::assertNull($this->findEvent($id)?->getClipPath(), 'La ligne ne référence aucun clip.');
        } finally {
            $this->removeEvent($id);
        }
    }

    public function testEventsPageRequiresLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', '/camera/events');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('Mot de passe', $client->getResponse()->getContent());
    }

    public function testEventsPageListsTheLatestEvent(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-event-page-test'));
        $csrf = $this->csrfToken($client);
        $camera = $this->uniqueCamera();

        $client->request(
            'POST',
            '/api/camera/events',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: $this->payload($camera, ['snapshot' => base64_encode($this->jpeg())]),
        );

        $client->request('GET', '/camera/events');
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString($camera, $client->getResponse()->getContent());
    }

    /** BinaryFileResponse streams from disk: getContent() is empty by design. */
    private function bodyOf($client): string
    {
        $response = $client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);

        return (string) file_get_contents($response->getFile()->getPathname());
    }

    private function findEvent(int $id): ?CameraEvent
    {
        static::getContainer()->get('doctrine')->getManager()->clear();

        return static::getContainer()->get('doctrine')->getRepository(CameraEvent::class)->find($id);
    }

    /** Nettoyage : la ligne et ses fichiers ne doivent pas fuiter vers les autres tests. */
    private function removeEvent(int $id): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $storage = static::getContainer()->get(CameraMediaStorage::class);
        $event = $entityManager->find(CameraEvent::class, $id);
        if ($event === null) {
            return;
        }
        $storage->delete($event->getSnapshotPath());
        $storage->delete($event->getClipPath());
        $storage->delete($event->getWebmPath());
        $entityManager->remove($event);
        $entityManager->flush();
    }

    private function absoluteOf(CameraMediaStorage $storage, ?string $relative): string
    {
        $absolute = $storage->absolutePath($relative);
        self::assertNotNull($absolute);

        return $absolute;
    }

    private function jpeg(): string
    {
        // Smallest thing that starts and ends like a JPEG: only the magic bytes
        // are validated, the image itself is never decoded server-side.
        return "\xFF\xD8\xFF\xE0".str_repeat("\x00", 32)."\xFF\xD9";
    }

    private function mp4(): string
    {
        return "\x00\x00\x00\x18ftypmp42".str_repeat("\x00", 64);
    }

    private function csrfToken($client): string
    {
        $client->request('GET', '/api/session');

        return json_decode($client->getResponse()->getContent(), true)['csrfToken'];
    }

    private function payload(string $camera, array $extra = []): string
    {
        return json_encode([
            'camera' => $camera,
            'detectedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'confidence' => 0.5,
        ] + $extra);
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
