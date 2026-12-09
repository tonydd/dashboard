<?php

namespace App\Tests\Service;

use App\Entity\CameraEvent;
use App\Repository\CameraEventRepository;
use App\Service\CameraMediaMaintenance;
use App\Service\CameraMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Balayage du volume média : orphelins, grâce et rattrapage des tailles NULL.
 *
 * Le service est instancié à la main sur un dossier média temporaire pour
 * garder les scénarios indépendants du volume configuré.
 */
final class CameraMediaMaintenanceTest extends KernelTestCase
{
    private string $mediaDir;
    private CameraMediaStorage $storage;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->mediaDir = sys_get_temp_dir().'/camera-maintenance-'.bin2hex(random_bytes(6));
        mkdir($this->mediaDir, 0o775, true);
        $this->storage = new CameraMediaStorage($this->mediaDir, 95);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->mediaDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->mediaDir);
        parent::tearDown();
    }

    public function testOrphanFileIsDeletedAndReported(): void
    {
        // Un fichier sans ligne correspondante : évènement supprimé entre-temps.
        $relative = '2024/01/02/999999-snapshot.jpg';
        touch($this->absolute($this->write($relative, 'orphan')), time() - 3600);

        // Grâce explicite à 0 : sinon la grâce par défaut (6 h) épargnerait
        // un fichier ne vieillissant que d'une heure et l'orphelin ne serait
        // jamais examiné.
        $result = $this->maintenance()->sweep(graceHours: 0);

        self::assertContains($relative, $result['orphans'], 'Le fichier est rapporté comme orphelin.');
        self::assertFileDoesNotExist($this->absolute($relative), 'L’orphelin est supprimé du disque.');
    }

    public function testFileYoungerThanTheGracePeriodIsSpared(): void
    {
        // La conversion ffmpeg peut durer longtemps : un fichier frais n'est
        // pas encore orphelin, la grâce doit l'épargner.
        $relative = '2024/01/02/888888-snapshot.jpg';
        $absolute = $this->absolute($this->write($relative, 'fresh'));

        $result = $this->maintenance()->sweep(graceHours: 24);

        self::assertSame([], $result['orphans'], 'Aucun fichier récent n’est rapporté.');
        self::assertFileExists($absolute, 'Le fichier sous grâce est conservé.');
    }

    public function testReferencedFileWithNullBytesColumnIsBackfilled(): void
    {
        // Ligne antérieure à la colonne snapshot_bytes : le fichier existe et
        // est référencé, le balayage renseigne la taille sans rien supprimer.
        $entityManager = $this->entityManager();
        $event = new CameraEvent('maintenance-test-'.bin2hex(random_bytes(4)), new \DateTimeImmutable('-2 hours'), 0.5);
        $entityManager->persist($event);
        $entityManager->flush();
        $event->setSnapshotPath($this->storage->storeSnapshot($event, str_repeat('J', 42)));
        // Le mtime doit précéder la coupure de grâce pour être examiné.
        touch($this->absolute($event->getSnapshotPath()), time() - 3600);
        $entityManager->flush();

        try {
            $result = $this->maintenance()->sweep(graceHours: 0);

            self::assertSame([], $result['orphans']);
            self::assertSame(1, $result['backfilled'], 'La taille manquante est rattrapée.');

            $entityManager->clear();
            $reloaded = $this->repository()->find($event->getId());
            self::assertNotNull($reloaded);
            self::assertSame(42, $reloaded->getSnapshotBytes());
            self::assertFileExists($this->absolute($reloaded->getSnapshotPath()));
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testDryRunReportsWithoutDeletingOrWriting(): void
    {
        $orphanRelative = '2024/01/02/777777-clip.webm';
        $orphanAbsolute = $this->absolute($this->write($orphanRelative, 'orphan'));
        touch($orphanAbsolute, time() - 3600);

        $entityManager = $this->entityManager();
        $event = new CameraEvent('maintenance-dry-'.bin2hex(random_bytes(4)), new \DateTimeImmutable('-2 hours'), 0.5);
        $entityManager->persist($event);
        $entityManager->flush();
        $event->setSnapshotPath($this->storage->storeSnapshot($event, str_repeat('J', 7)));
        touch($this->absolute($event->getSnapshotPath()), time() - 3600);
        $entityManager->flush();

        try {
            $result = $this->maintenance()->sweep(dryRun: true, graceHours: 0);

            self::assertContains($orphanRelative, $result['orphans'], 'Le rapport liste l’orphelin même à sec.');
            self::assertSame(0, $result['backfilled'], 'Aucune taille n’est renseignée en simulation.');
            self::assertFileExists($orphanAbsolute, 'Rien n’est supprimé en simulation.');
            self::assertFileExists($this->absolute($event->getSnapshotPath()));

            $entityManager->clear();
            $reloaded = $this->repository()->find($event->getId());
            self::assertNotNull($reloaded);
            self::assertNull($reloaded->getSnapshotBytes(), 'La colonne reste NULL en simulation.');
        } finally {
            $this->removeEvent($event);
        }
    }

    private function maintenance(): CameraMediaMaintenance
    {
        return new CameraMediaMaintenance(
            $this->storage,
            $this->repository(),
            $this->entityManager(),
            static::getContainer()->get(LoggerInterface::class),
            6,
        );
    }

    private function write(string $relative, string $contents): string
    {
        $absolute = $this->storage->absolutePath($relative, createDirectory: true);
        self::assertNotNull($absolute);
        file_put_contents($absolute, $contents);

        return $relative;
    }

    private function absolute(?string $relative): string
    {
        $absolute = $this->storage->absolutePath($relative);
        self::assertNotNull($absolute, 'Le chemin relatif doit rester dans le dossier média.');

        return $absolute;
    }

    private function removeEvent(CameraEvent $event): void
    {
        $entityManager = $this->entityManager();
        $this->storage->delete($event->getSnapshotPath());
        $this->storage->delete($event->getClipPath());
        $this->storage->delete($event->getWebmPath());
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

    private function repository(): CameraEventRepository
    {
        return $this->entityManager()->getRepository(CameraEvent::class);
    }
}
