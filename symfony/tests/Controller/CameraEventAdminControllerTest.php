<?php

namespace App\Tests\Controller;

use App\Entity\CameraEvent;
use App\Entity\DashboardUser;
use App\Message\TranscodeCameraClip;
use App\Service\CameraMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CameraEventAdminControllerTest extends WebTestCase
{
    public function testListRequiresLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ornithorynque/camera-events');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('Mot de passe', (string) $client->getResponse()->getContent());
    }

    public function testListIsRefusedToViewers(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-viewer-list'));

        $client->request('GET', '/ornithorynque/camera-events');

        self::assertResponseStatusCodeSame(403);
    }

    public function testListShowsTheLatestEventWithItsSnapshot(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-list', ['ROLE_ADMIN']));
        $event = $this->createEvent(withSnapshot: true);

        try {
            $crawler = $client->request('GET', '/ornithorynque/camera-events');
            $content = (string) $client->getResponse()->getContent();

            self::assertResponseIsSuccessful();
            self::assertGreaterThanOrEqual(1, $crawler->filter('.admin-camera-events .admin-camera-event')->count());
            self::assertStringContainsString($event->getCamera(), $content);
            self::assertStringContainsString('/api/camera/events/'.$event->getId().'/snapshot.jpg', $content);
            self::assertStringContainsString('Sans vidéo', $content);
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testListFiltersOnOneCamera(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-filter', ['ROLE_ADMIN']));
        $event = $this->createEvent(withSnapshot: true);

        try {
            $client->request('GET', '/ornithorynque/camera-events?camera='.$event->getCamera());
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->countEventCards((string) $client->getResponse()->getContent()));

            $client->request('GET', '/ornithorynque/camera-events?camera=aucune-'.bin2hex(random_bytes(4)));
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Aucun mouvement enregistré', (string) $client->getResponse()->getContent());
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testDetailFallsBackToTheMp4WhileTheConversionIsPending(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-detail-mp4', ['ROLE_ADMIN']));
        $event = $this->createEvent(withSnapshot: true, withMp4: true);

        try {
            $client->request('GET', '/ornithorynque/camera-events/'.$event->getId());
            $content = (string) $client->getResponse()->getContent();

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('/api/camera/events/'.$event->getId().'/clip.mp4', $content);
            self::assertStringContainsString('conversion WebM en attente', $content);
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testDetailPlaysTheWebmRendition(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-detail-webm', ['ROLE_ADMIN']));
        $event = $this->createEvent(withSnapshot: true, withWebm: true);

        try {
            $client->request('GET', '/ornithorynque/camera-events/'.$event->getId());
            self::assertResponseIsSuccessful();
            self::assertStringContainsString(
                '/api/camera/events/'.$event->getId().'/clip.webm',
                (string) $client->getResponse()->getContent(),
            );

            $client->request('GET', '/api/camera/events/'.$event->getId().'/clip.webm');
            self::assertResponseStatusCodeSame(200);
            self::assertSame('video/webm', $client->getResponse()->headers->get('Content-Type'));
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testListShowsTheMediaUsageBlock(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-media', ['ROLE_ADMIN']));
        $event = $this->createEvent(withSnapshot: true);

        try {
            $client->request('GET', '/ornithorynque/camera-events');
            $content = (string) $client->getResponse()->getContent();

            self::assertResponseIsSuccessful();
            // Bloc d'occupation : octets utilisés, budget et nombre d'événements.
            self::assertStringContainsString('Go occupés', $content);
            self::assertMatchesRegularExpression('/\d+ événements?/', $content);
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testDetailOfAReleasedVideoExplainsTheDiskBudget(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-released', ['ROLE_ADMIN']));
        // Un cliché sans aucune vidéo : la rétention a libéré le WebM.
        $event = $this->createEvent(withSnapshot: true);

        try {
            $client->request('GET', '/ornithorynque/camera-events/'.$event->getId());
            $content = (string) $client->getResponse()->getContent();

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Vidéo libérée (budget disque).', $content);
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testDetailOfAnUnknownEventIsNotFound(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-missing', ['ROLE_ADMIN']));

        $client->request('GET', '/ornithorynque/camera-events/999999');

        self::assertResponseStatusCodeSame(404);
    }

    public function testRetranscodeQueuesTheConversion(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-retry', ['ROLE_ADMIN']));
        $event = $this->createEvent(withMp4: true);

        try {
            $token = $this->retranscodeToken($client, (int) $event->getId());

            static::getContainer()->get('messenger.transport.async')->reset();
            $client->request('POST', '/ornithorynque/camera-events/'.$event->getId().'/retranscode', [
                '_csrf_token' => $token,
            ]);

            self::assertResponseStatusCodeSame(302);
            self::assertStringStartsWith(
                '/ornithorynque/camera-events/'.$event->getId(),
                (string) $client->getResponse()->headers->get('Location'),
            );
            $sent = static::getContainer()->get('messenger.transport.async')->getSent();
            self::assertCount(1, $sent);
            self::assertInstanceOf(TranscodeCameraClip::class, $sent[0]->getMessage());
            self::assertSame($event->getId(), $sent[0]->getMessage()->eventId);
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testRetranscodeWithoutCsrfTokenIsRejected(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistUser('camera-admin-retry-csrf', ['ROLE_ADMIN']));
        $event = $this->createEvent(withMp4: true);

        try {
            static::getContainer()->get('messenger.transport.async')->reset();

            $client->request('POST', '/ornithorynque/camera-events/'.$event->getId().'/retranscode', [
                '_csrf_token' => 'forged-'.bin2hex(random_bytes(16)),
            ]);

            // A forged token is refused by the security layer, which answers
            // through the API entry point rather than the default 403 page.
            self::assertResponseStatusCodeSame(401);
            self::assertCount(0, static::getContainer()->get('messenger.transport.async')->getSent());
        } finally {
            $this->removeEvent($event);
        }
    }

    /** Creates an event with the media a scenario needs; the caller cleans up. */
    private function createEvent(bool $withSnapshot = false, bool $withMp4 = false, bool $withWebm = false): CameraEvent
    {
        $entityManager = $this->entityManager();
        $storage = $this->storage();
        $event = new CameraEvent('admin-test-'.bin2hex(random_bytes(4)), new \DateTimeImmutable(), 0.42);
        $entityManager->persist($event);
        $entityManager->flush();

        if ($withSnapshot) {
            $event->setSnapshotPath($storage->storeSnapshot($event, $this->jpeg()));
        }
        if ($withMp4) {
            $relative = $storage->clipPath($event);
            $this->writeFile($relative, "\x00\x00\x00\x18ftypmp42");
            $event->setClipPath($relative)->setClipBytes(12)->setClipDurationMs(10_000);
        }
        if ($withWebm) {
            $relative = $storage->webmPath($event);
            $this->writeFile($relative, 'webm-bytes');
            $event->setWebmPath($relative)->setWebmBytes(10);
        }
        $entityManager->flush();

        return $event;
    }

    private function jpeg(): string
    {
        // Only the magic bytes are validated server-side: the image is never
        // decoded, so a stub is enough to exercise the page.
        return "\xFF\xD8\xFF\xE0".str_repeat("\x00", 16)."\xFF\xD9";
    }

    private function writeFile(string $relative, string $contents): void
    {
        $absolute = $this->storage()->absolutePath($relative, createDirectory: true);
        self::assertNotNull($absolute);

        file_put_contents($absolute, $contents);
    }

    private function countEventCards(string $html): int
    {
        return preg_match_all('/class="admin-camera-event["\s]/', $html);
    }

    /** @param list<string> $roles */
    private function persistUser(string $username, array $roles = ['ROLE_VIEWER']): DashboardUser
    {
        $entityManager = $this->entityManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        if (($existing = $repository->findOneBy(['username' => $username])) !== null) {
            return $existing;
        }

        $user = new DashboardUser($username);
        $user->setPassword('unused');
        $user->setRoles($roles);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function retranscodeToken($client, int $eventId): string
    {
        $crawler = $client->request('GET', '/ornithorynque/camera-events/'.$eventId);
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('.admin-camera-event-actions input[name="_csrf_token"]')->attr('value');
    }

    private function removeEvent(CameraEvent $event): void
    {
        $entityManager = $this->entityManager();
        $storage = $this->storage();
        $storage->delete($event->getSnapshotPath());
        $storage->delete($event->getClipPath());
        $storage->delete($event->getWebmPath());

        $managed = $entityManager->find(CameraEvent::class, $event->getId());
        if ($managed !== null) {
            $entityManager->remove($managed);
            $entityManager->flush();
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function storage(): CameraMediaStorage
    {
        return static::getContainer()->get(CameraMediaStorage::class);
    }
}
