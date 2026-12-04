<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Vérifie que les pages servies embarquent bien les métadonnées PWA
 * (manifeste + balises Apple) nécessaires à l'installation sur smartphone.
 */
final class PwaMetaTest extends WebTestCase
{
    public function testLoginPageExposesPwaMetadata(): void
    {
        $client = static::createClient();
        $client->request('GET', '/tablet');
        self::assertResponseIsSuccessful();
        $html = $client->getResponse()->getContent();

        self::assertStringContainsString('rel="manifest" href="/manifest.json"', $html);
        self::assertStringContainsString('rel="apple-touch-icon" href="/app-icons/icon-192.png"', $html);
        self::assertStringContainsString('name="apple-mobile-web-app-capable" content="yes"', $html);
        self::assertStringContainsString('name="mobile-web-app-capable" content="yes"', $html);
        self::assertStringContainsString('name="apple-mobile-web-app-status-bar-style"', $html);
        self::assertStringContainsString('name="theme-color"', $html);
    }

    public function testManifestIsInstallable(): void
    {
        // Fichier statique servi par le serveur web : lu directement sur le disque.
        $manifestPath = dirname(__DIR__, 2).'/public/manifest.json';
        self::assertFileExists($manifestPath);
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        self::assertIsArray($manifest);

        self::assertSame('fr', $manifest['lang']);
        self::assertNotEmpty($manifest['name']);
        self::assertNotEmpty($manifest['short_name']);
        self::assertSame('/tablet', $manifest['start_url']);
        self::assertContains($manifest['display'], ['standalone', 'fullscreen', 'minimal-ui']);
        self::assertContains('standalone', $manifest['display_override']);

        $sizes = array_column($manifest['icons'], 'sizes');
        self::assertContains('192x192', $sizes, 'Icône 192 requise pour l’installabilité.');
        self::assertContains('512x512', $sizes, 'Icône 512 requise pour l’installabilité.');
        $maskable = array_filter($manifest['icons'], static fn (array $icon) => str_contains($icon['purpose'] ?? '', 'maskable'));
        self::assertNotEmpty($maskable, 'Au moins une icône maskable (Android).');
    }
}
