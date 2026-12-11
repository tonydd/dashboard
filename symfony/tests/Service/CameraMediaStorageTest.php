<?php

namespace App\Tests\Service;

use App\Service\CameraMediaStorage;
use PHPUnit\Framework\TestCase;

/**
 * Arborescence réelle Y/m/d créée dans un dossier temporaire, nettoyé en tearDown.
 */
final class CameraMediaStorageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/camera-storage-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
        parent::tearDown();
    }

    public function testUsedBytesAndScanFilesWalkTheDateTree(): void
    {
        $storage = new CameraMediaStorage($this->root, 95);
        $this->write('2025/01/02/11-snapshot.jpg', '12345');
        $this->write('2025/01/02/11-clip.webm', '123');
        $this->write('2025/06/07/42-clip.mp4', '1234');

        self::assertSame(12, $storage->usedBytes(), 'La somme couvre tous les jours de l’arborescence.');

        $relative = [];
        foreach ($storage->scanFiles() as $path => $size) {
            $relative[$path] = $size;
        }
        // L’ordre de parcours dépend du système de fichiers : on trie avant de comparer.
        ksort($relative);
        self::assertSame(
            [
                '2025/01/02/11-clip.webm' => 3,
                '2025/01/02/11-snapshot.jpg' => 5,
                '2025/06/07/42-clip.mp4' => 4,
            ],
            $relative,
            'scanFiles() rend les chemins relatifs à la racine avec leur taille.',
        );
    }

    public function testUsedBytesIsZeroWithoutAnyFile(): void
    {
        self::assertSame(0, (new CameraMediaStorage($this->root, 95))->usedBytes());
    }

    public function testIsNearlyFullFollowsTheThreshold(): void
    {
        // Seuil 0 % : le disque hôte est toujours « à au moins 0 % » occupé.
        self::assertTrue((new CameraMediaStorage($this->root, 0))->isNearlyFull());
        // Seuil 100 % : aucun disque réel n'est jamais totalement plein.
        self::assertFalse((new CameraMediaStorage($this->root, 100))->isNearlyFull());
    }

    public function testFreeSpaceAndTotalBytesArePositive(): void
    {
        $storage = new CameraMediaStorage($this->root, 95);

        self::assertNotNull($storage->freeSpaceBytes());
        self::assertGreaterThan(0, $storage->freeSpaceBytes());
        self::assertNotNull($storage->totalBytes());
        self::assertGreaterThan(0, $storage->totalBytes());
    }

    public function testAbsolutePathRefusesPathTraversal(): void
    {
        $storage = new CameraMediaStorage($this->root, 95);

        self::assertNull($storage->absolutePath('2025/01/../../etc/passwd'), 'Un « .. » doit faire refuser le chemin.');
        self::assertNull($storage->absolutePath('..'));
        self::assertNull($storage->absolutePath(null));
        self::assertNull($storage->absolutePath(''));
        self::assertSame($this->root.'/2025/01/02/11-snapshot.jpg', $storage->absolutePath('2025/01/02/11-snapshot.jpg'));
    }

    private function write(string $relative, string $contents): void
    {
        $storage = new CameraMediaStorage($this->root, 95);
        $absolute = $storage->absolutePath($relative, createDirectory: true);
        self::assertNotNull($absolute);
        file_put_contents($absolute, $contents);
    }
}
