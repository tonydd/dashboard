<?php

namespace App\Tests\Service;

use App\Entity\CameraEvent;
use App\Repository\CameraEventRepository;
use App\Service\CameraEventRetention;
use App\Service\CameraMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Budget global d'espace et quota glissant par caméra.
 *
 * Les services sont instanciés à la main avec des valeurs de budget et de
 * quota de test, sur un dossier média temporaire, pour rendre les seuils
 * nets et indépendants de la configuration du conteneur.
 */
final class CameraEventRetentionTest extends KernelTestCase
{
    private string $mediaDir;
    private CameraMediaStorage $storage;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->mediaDir = sys_get_temp_dir().'/camera-retention-'.bin2hex(random_bytes(6));
        mkdir($this->mediaDir, 0o775, true);
        $this->storage = new CameraMediaStorage($this->mediaDir, 95);

        // sumDurableBytes() et findOldest*() portent sur toute la table
        // camera_event, partagée avec les autres classes de tests : on la vide
        // pour que les budgets de test contrôlent réellement tout l'occupé.
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM camera_event');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->mediaDir);
        parent::tearDown();
    }

    public function testBudgetNotExceededKeepsEverything(): void
    {
        $events = [
            $this->createEvent('budget-ok-a', new \DateTimeImmutable('-10 minutes'), 100, 200),
            $this->createEvent('budget-ok-b', new \DateTimeImmutable('-5 minutes'), 100, 200),
        ];

        try {
            $this->retention(budgetBytes: 1000, quota: 5)->enforceMediaBudget();

            foreach ($events as $event) {
                self::assertNotNull($event->getWebmPath(), 'Rien n’est libéré sous le budget.');
                self::assertSame(200, $event->getWebmBytes());
                self::assertFileExists($this->absolute($event->getWebmPath()));
                self::assertFileExists($this->absolute($event->getSnapshotPath()));
            }
        } finally {
            foreach ($events as $event) {
                $this->removeEvent($event);
            }
        }
    }

    public function testBudgetOverrunReleasesTheOldestWebmsAndKeepsTheEvents(): void
    {
        $events = [
            $this->createEvent('budget-webm-a', new \DateTimeImmutable('-30 minutes'), 100, 500),
            $this->createEvent('budget-webm-b', new \DateTimeImmutable('-20 minutes'), 100, 500),
            $this->createEvent('budget-webm-c', new \DateTimeImmutable('-10 minutes'), 100, 500),
        ];
        // 1 800 octets occupés pour un budget de 1 000 (cible 950) : deux
        // libérations ramènent à 800 et la purge s'arrête là — le WebM le plus
        // récent reste, la ligne et le cliché de chaque événement survivent.
        $webmPaths = array_map(fn (CameraEvent $event) => $event->getWebmPath(), $events);

        try {
            $this->retention(budgetBytes: 1000, quota: 5)->enforceMediaBudget();

            $repository = $this->repository();
            foreach ([$events[0], $events[1]] as $released) {
                $reloaded = $repository->find($released->getId());
                self::assertNotNull($reloaded, 'La ligne de l’événement est conservée.');
                self::assertNull($reloaded->getWebmPath(), 'Le WebM est libéré.');
                self::assertNull($reloaded->getWebmBytes());
                self::assertNull($reloaded->getClipPath());
                self::assertNull($reloaded->getClipBytes());
                self::assertSame(100, $reloaded->getSnapshotBytes(), 'Le cliché est conservé.');
                self::assertFileDoesNotExist($this->absolute($webmPaths[0]), 'Le fichier WebM est supprimé du disque.');
                self::assertFileDoesNotExist($this->absolute($webmPaths[1]));
                self::assertFileExists($this->absolute($released->getSnapshotPath()));
            }

            // Pas de sur-purge : le plus récent garde sa vidéo.
            $kept = $repository->find($events[2]->getId());
            self::assertNotNull($kept);
            self::assertSame($webmPaths[2], $kept->getWebmPath(), 'Le WebM le plus récent est intact.');
            self::assertSame(500, $kept->getWebmBytes());
            self::assertFileExists($this->absolute($webmPaths[2]));
        } finally {
            foreach ($events as $event) {
                $this->removeEvent($event);
            }
        }
    }

    public function testBudgetOverrunWithoutAnyWebmDeletesWholeEventsOldestFirst(): void
    {
        // Deux événements à cliché seul, 1 200 octets pour un budget de 500 :
        // plus aucun WebM à libérer, les événements entiers partent.
        $oldest = $this->createEvent('budget-snap-a', new \DateTimeImmutable('-20 minutes'), 600, 0);
        $newest = $this->createEvent('budget-snap-b', new \DateTimeImmutable('-10 minutes'), 600, 0);
        // Identifiants et chemins sont relevés avant la purge : une entité
        // supprimée perd son identifiant et ses chemins.
        $oldestId = $oldest->getId();
        $newestId = $newest->getId();
        $oldestSnapshot = $oldest->getSnapshotPath();
        $newestSnapshot = $newest->getSnapshotPath();

        try {
            $this->retention(budgetBytes: 500, quota: 5)->enforceMediaBudget();

            $repository = $this->repository();
            self::assertNull($repository->find($oldestId), 'L’événement le plus ancien est supprimé.');
            self::assertNull($repository->find($newestId), 'L’événement le plus récent est supprimé à son tour.');
            self::assertFileDoesNotExist($this->absolute($oldestSnapshot), 'Le cliché part avec la ligne.');
            self::assertFileDoesNotExist($this->absolute($newestSnapshot));
        } finally {
            $this->removeEvent($oldest);
            $this->removeEvent($newest);
        }
    }

    public function testPurgeStopsOnceUsageIsUnderNinetyFivePercent(): void
    {
        // Six événements de 100 o de cliché + 500 o de WebM = 3 600 o pour un
        // budget de 2 000 (cible 1 900) : libérer un WebM décrémente de 500 o,
        // la purge s'arrête dès la quatrième (1 600 o <= 1 900 o). Exactement
        // quatre WebM libérés prouve qu'aucun lot entier n'est sur-purgé.
        $events = [];
        for ($i = 0; $i < 6; $i++) {
            $events[] = $this->createEvent('budget-95', new \DateTimeImmutable(sprintf('-%d minutes', 60 - $i * 10)), 100, 500);
        }
        // Les chemins sont capturés avant l'appel : releaseVideo() remet
        // webmPath à NULL sur les entités gérées, on ne peut plus s'appuyer
        // dessus après coup pour vérifier les fichiers.
        $webmPaths = array_map(fn (CameraEvent $event) => $event->getWebmPath(), $events);
        $snapshotPaths = array_map(fn (CameraEvent $event) => $event->getSnapshotPath(), $events);

        try {
            $this->retention(budgetBytes: 2000, quota: 5)->enforceMediaBudget();

            $repository = $this->repository();
            // (a) L'occupation finale est sous 95 % du budget…
            $final = $repository->sumDurableBytes();
            self::assertSame(1600, $final);
            self::assertLessThanOrEqual(1900, $final);
            // (b) … les WebM les plus récents sont intacts…
            foreach ([4, 5] as $keptIndex) {
                $reloaded = $repository->find($events[$keptIndex]->getId());
                self::assertNotNull($reloaded);
                self::assertSame($webmPaths[$keptIndex], $reloaded->getWebmPath());
                self::assertSame(500, $reloaded->getWebmBytes());
                self::assertFileExists($this->absolute($webmPaths[$keptIndex]));
                self::assertFileExists($this->absolute($snapshotPaths[$keptIndex]));
            }
            // (c) … et le nombre de WebM libérés est exactement celui attendu.
            $releasedCount = 0;
            foreach ($events as $index => $event) {
                $reloaded = $repository->find($event->getId());
                self::assertNotNull($reloaded, 'Seule la vidéo part, jamais la ligne.');
                if ($reloaded->getWebmPath() === null) {
                    $releasedCount++;
                    self::assertFileDoesNotExist($this->absolute($webmPaths[$index]), 'Le fichier WebM libéré est supprimé du disque.');
                    self::assertFileExists($this->absolute($snapshotPaths[$index]), 'Le cliché survit à la libération.');
                }
            }
            self::assertSame(4, $releasedCount, 'Exactement quatre WebM libérés : pas de sur-purge de lot.');
        } finally {
            foreach ($events as $event) {
                $this->removeEvent($event);
            }
        }
    }

    public function testDailyQuotaReleasesTheOldestVideoOfTheSameCameraOnly(): void
    {
        // Trois vidéos pour la caméra A avec un quota de 2 : la plus ancienne
        // est libérée, jamais l'événement courant ; la caméra B n'est pas touchée.
        $oldest = $this->createEvent('quota-a', new \DateTimeImmutable('-6 minutes'), 10, 50);
        $middle = $this->createEvent('quota-a', new \DateTimeImmutable('-4 minutes'), 10, 50);
        $current = $this->createEvent('quota-a', new \DateTimeImmutable('-2 minutes'), 10, 50);
        $other = $this->createEvent('quota-b', new \DateTimeImmutable('-5 minutes'), 10, 50);
        // Chemins capturés avant l'appel : releaseVideo() met webmPath à NULL
        // sur l'entité libérée, on n'interroge plus l'entité pour les fichiers.
        $webmPaths = [
            'oldest' => $oldest->getWebmPath(),
            'middle' => $middle->getWebmPath(),
            'current' => $current->getWebmPath(),
            'other' => $other->getWebmPath(),
        ];

        try {
            $this->retention(budgetBytes: 1_000_000, quota: 2)->enforceDailyVideoQuota($current);

            $repository = $this->repository();
            $released = $repository->find($oldest->getId());
            self::assertNotNull($released, 'L’événement le plus ancien reste en base.');
            self::assertNull($released->getWebmPath(), 'Sa vidéo est libérée.');
            self::assertFileDoesNotExist($this->absolute($webmPaths['oldest']), 'Le fichier WebM libéré est supprimé.');
            self::assertFileExists($this->absolute($oldest->getSnapshotPath()), 'Le cliché survit à la libération.');

            foreach (['middle' => $middle, 'current' => $current, 'other' => $other] as $key => $kept) {
                $reloaded = $repository->find($kept->getId());
                self::assertNotNull($reloaded);
                self::assertSame($webmPaths[$key], $reloaded->getWebmPath(), 'La vidéo reste intacte.');
                self::assertSame(50, $reloaded->getWebmBytes());
                self::assertFileExists($this->absolute($webmPaths[$key]));
            }
        } finally {
            foreach ([$oldest, $middle, $current, $other] as $event) {
                $this->removeEvent($event);
            }
        }
    }

    public function testVideoOlderThanTwentyFourHoursIsOutsideTheQuotaWindow(): void
    {
        // Une vidéo de 48 h est hors fenêtre : elle n'est ni comptée ni rotatée.
        $old = $this->createEvent('quota-window', new \DateTimeImmutable('-48 hours'), 10, 50);
        $current = $this->createEvent('quota-window', new \DateTimeImmutable('-1 minute'), 10, 50);
        $oldWebmPath = $old->getWebmPath();

        try {
            $this->retention(budgetBytes: 1_000_000, quota: 2)->enforceDailyVideoQuota($current);

            $repository = $this->repository();
            $reloaded = $repository->find($old->getId());
            self::assertNotNull($reloaded);
            self::assertSame($oldWebmPath, $reloaded->getWebmPath(), 'La vidéo hors fenêtre est conservée.');
            self::assertFileExists($this->absolute($oldWebmPath));

            $currentReloaded = $repository->find($current->getId());
            self::assertNotNull($currentReloaded);
            self::assertNotNull($currentReloaded->getWebmPath(), 'L’événement courant n’est jamais libéré.');
        } finally {
            $this->removeEvent($old);
            $this->removeEvent($current);
        }
    }

    public function testMediaUsageReportsBytesBudgetPercentAndOldestEvent(): void
    {
        // La table est vidée en setUp : les assertions peuvent être exactes.
        $first = $this->createEvent('usage-a', new \DateTimeImmutable('-10 minutes'), 100, 200);
        $second = $this->createEvent('usage-b', new \DateTimeImmutable('-5 minutes'), 300, 400);

        try {
            $usage = $this->retention(budgetBytes: 2000, quota: 5)->mediaUsage();

            self::assertSame(1000, $usage['usedBytes']);
            self::assertSame(2000, $usage['budgetBytes']);
            self::assertSame(50, $usage['usedPercent']);
            self::assertSame(2, $usage['events']);
            self::assertSame($first->getDetectedAt()->format(\DateTimeInterface::ATOM), $usage['oldestDetectedAt']?->format(\DateTimeInterface::ATOM));
        } finally {
            $this->removeEvent($first);
            $this->removeEvent($second);
        }
    }

    private function retention(int $budgetBytes, int $quota): CameraEventRetention
    {
        return new CameraEventRetention(
            $this->entityManager(),
            $this->repository(),
            $this->storage,
            $budgetBytes,
            $quota,
        );
    }

    private function createEvent(string $camera, \DateTimeImmutable $detectedAt, int $snapshotBytes, int $webmBytes): CameraEvent
    {
        $entityManager = $this->entityManager();
        $event = new CameraEvent($camera, $detectedAt, 0.5);
        $entityManager->persist($event);
        $entityManager->flush();

        $relativeSnapshot = $this->storage->storeSnapshot($event, str_repeat('S', $snapshotBytes) ?: 'x');
        $event->setSnapshotPath($relativeSnapshot)->setSnapshotBytes($snapshotBytes);

        if ($webmBytes > 0) {
            $relativeWebm = $this->storage->webmPath($event);
            $absolute = $this->storage->absolutePath($relativeWebm, createDirectory: true);
            self::assertNotNull($absolute);
            file_put_contents($absolute, str_repeat('W', $webmBytes));
            $event->setWebmPath($relativeWebm)->setWebmBytes($webmBytes);
        }
        $entityManager->flush();

        return $event;
    }

    private function absolute(?string $relative): string
    {
        $absolute = $this->storage->absolutePath($relative);
        self::assertNotNull($absolute, 'Le chemin relatif doit rester dans le dossier média.');

        return $absolute;
    }

    /** Nettoyage idempotent : ne rien faire si la purge a déjà tout supprimé. */
    private function removeEvent(CameraEvent $event): void
    {
        $id = $event->getId();
        if ($id === null) {
            return;
        }
        $entityManager = $this->entityManager();
        $managed = $entityManager->find(CameraEvent::class, $id);
        if ($managed === null) {
            return; // Ligne déjà supprimée (par la purge elle-même, par exemple).
        }
        $this->storage->delete($managed->getSnapshotPath());
        $this->storage->delete($managed->getClipPath());
        $this->storage->delete($managed->getWebmPath());
        $entityManager->remove($managed);
        $entityManager->flush();
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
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
