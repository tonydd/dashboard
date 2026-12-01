<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminControllerTest extends WebTestCase
{
    public function testAdminPageRendersLoginForAnonymousUsers(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ornithorynque');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#dashboard-login');
    }

    public function testAdminPageRequiresAdminRole(): void
    {
        $client = static::createClient();
        $viewer = $this->persistUser('admin-viewer-role-test', ['ROLE_VIEWER']);
        $client->loginUser($viewer);

        try {
            $client->request('GET', '/ornithorynque');

            self::assertResponseStatusCodeSame(403);
        } finally {
            $this->removeUser($viewer);
        }
    }

    public function testAdminPageRendersSectionsForAdmin(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-page-test', ['ROLE_ADMIN', 'ROLE_VIEWER']);
        $client->loginUser($admin);

        try {
            $client->request('GET', '/ornithorynque');

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.admin-menu');
            self::assertSelectorExists('.admin-stats');
            self::assertSelectorExists('.admin-settings');
            self::assertSelectorExists('.admin-keyvalue-form');
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testSaveKeyValueStoresJsonAndHandlesErrors(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-keyvalue-test', ['ROLE_ADMIN', 'ROLE_VIEWER']);
        $client->loginUser($admin);

        try {
            // The CSRF token is bound to the session, so it is taken from the rendered form.
            $crawler = $client->request('GET', '/ornithorynque');
            self::assertResponseIsSuccessful();

            $csrfToken = $crawler->filter('.admin-keyvalue-form input[name="_csrf_token"]')->attr('value');

            // Valid JSON is stored.
            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => $csrfToken,
                'key' => KeyValueKey::DashboardSlideshowDurationSeconds->value,
                'value' => '1800',
            ]);
            self::assertResponseRedirects();

            $repository = static::getContainer()->get(KeyValueRepository::class);
            self::assertSame(1800, $repository->getValue(KeyValueKey::DashboardSlideshowDurationSeconds));

            // Invalid JSON redirects with an error and stores nothing new.
            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => $csrfToken,
                'key' => KeyValueKey::DashboardSlideshowDurationSeconds->value,
                'value' => '{not json',
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-error', 'JSON valide');
            self::assertSame(1800, $repository->getValue(KeyValueKey::DashboardSlideshowDurationSeconds));

            // Delete removes the row.
            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => $csrfToken,
                'key' => KeyValueKey::DashboardSlideshowDurationSeconds->value,
                'action' => 'delete',
            ]);
            self::assertResponseRedirects();

            static::getContainer()->get('doctrine')->getManager()->clear();

            // The test client may reboot the kernel between requests, so a
            // repository handle held from before the delete could serve a
            // stale per-boot cache: re-fetch the current one.
            $repository = static::getContainer()->get(KeyValueRepository::class);
            self::assertNull($repository->getValue(KeyValueKey::DashboardSlideshowDurationSeconds));
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testSaveKeyValueRejectsOutOfRangeSlideshowSeconds(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-keyvalue-range-test', ['ROLE_ADMIN', 'ROLE_VIEWER']);
        $client->loginUser($admin);

        $repository = static::getContainer()->get(KeyValueRepository::class);
        $key = KeyValueKey::DashboardSlideshowReturnSeconds;

        try {
            $crawler = $client->request('GET', '/ornithorynque');
            $csrfToken = $crawler->filter('.admin-setting input[name="_csrf_token"]')->attr('value');

            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => $csrfToken,
                'key' => $key->value,
                'value' => '10',
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-error', 'secondes attendu');
            self::assertNull($repository->getValue($key));
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testSaveKeyValueRejectsInvalidCsrfToken(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-keyvalue-csrf-test', ['ROLE_ADMIN', 'ROLE_VIEWER']);
        $client->loginUser($admin);

        try {
            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => 'forged-token',
                'key' => KeyValueKey::DashboardSlideshowReturnSeconds->value,
                'value' => '600',
            ]);

            // A forged token is rejected by the security layer, which answers
            // through the API entry point rather than the default 403 page.
            self::assertResponseStatusCodeSame(401);

            $repository = static::getContainer()->get(KeyValueRepository::class);
            self::assertNull($repository->getValue(KeyValueKey::DashboardSlideshowReturnSeconds));
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testSaveKeyValueRefusesUnknownKeys(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-keyvalue-unknown-test', ['ROLE_ADMIN', 'ROLE_VIEWER']);
        $client->loginUser($admin);

        try {
            $crawler = $client->request('GET', '/ornithorynque');
            $csrfToken = $crawler->filter('.admin-setting input[name="_csrf_token"]')->attr('value');

            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => $csrfToken,
                'key' => 'not-a-real-key',
                'value' => '1',
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-error', 'Clé inconnue');
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testNewKeyValueCanBeCreatedThenDeleted(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-keyvalue-create-test', ['ROLE_ADMIN', 'ROLE_VIEWER']);
        $client->loginUser($admin);
        $key = KeyValueKey::DashboardSlideshowReturnSeconds;

        try {
            $crawler = $client->request('GET', '/ornithorynque');
            $csrfToken = $crawler->filter('.admin-setting input[name="_csrf_token"]')->attr('value');

            // A key missing from the DB shows up in the "Nouvelle clé" select.
            self::assertSelectorExists('.admin-keyvalue-new select option[value="' . $key->value . '"]');

            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => $csrfToken,
                'key' => $key->value,
                'value' => '600',
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-ok', 'enregistrée');

            $repository = static::getContainer()->get(KeyValueRepository::class);
            self::assertSame(600, $repository->getValue($key));

            // Once stored it leaves the "Nouvelle clé" select and gets a raw row.
            $crawler = $client->request('GET', '/ornithorynque');
            self::assertSelectorNotExists('.admin-keyvalue-new select option[value="' . $key->value . '"]');
            self::assertSelectorExists('.admin-keyvalue-form input[name="key"][value="' . $key->value . '"]');

            // Deleting removes the row and shows the confirmation.
            $client->request('POST', '/ornithorynque/key-value', [
                '_csrf_token' => $csrfToken,
                'key' => $key->value,
                'action' => 'delete',
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-ok', 'supprimée');
            self::assertNull($repository->getValue($key));
        } finally {
            $this->removeUser($admin);
        }
    }

    private function persistUser(string $username, array $roles): DashboardUser
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $existing = $em->getRepository(DashboardUser::class)->findOneBy(['username' => $username]);
        if ($existing instanceof DashboardUser) {
            return $existing;
        }

        $user = new DashboardUser($username);
        $user->setRoles($roles);
        $user->setPassword('unused');
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function removeUser(DashboardUser $user): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $managed = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($managed instanceof DashboardUser) {
            $em->remove($managed);
            $em->flush();
        }
    }
}
