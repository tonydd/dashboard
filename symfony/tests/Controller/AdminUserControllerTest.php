<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Service\TrustedDeviceService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminUserControllerTest extends WebTestCase
{
    public function testIndexRendersLoginForAnonymousUsers(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ornithorynque/users');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#dashboard-login');
    }

    public function testIndexRequiresAdminRole(): void
    {
        $client = static::createClient();
        $viewer = $this->persistUser('admin-users-viewer-test', ['ROLE_VIEWER']);
        $client->loginUser($viewer);

        try {
            $client->request('GET', '/ornithorynque/users');

            self::assertResponseStatusCodeSame(403);
        } finally {
            $this->removeUser($viewer);
        }
    }

    public function testIndexListsUsersForAdmin(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-list-test', ['ROLE_ADMIN']);
        $other = $this->persistUser('admin-users-list-other', ['ROLE_VIEWER']);
        $client->loginUser($admin);

        try {
            $client->request('GET', '/ornithorynque/users');

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.admin-users-create input[name="_csrf_token"]');
            self::assertSelectorExists('.admin-users-list .admin-user-row');
            self::assertSelectorTextContains('.admin-user-row', 'admin-users-list-other');
            self::assertSelectorExists('.admin-badge-self');
        } finally {
            $this->removeUser($admin);
            $this->removeUser($other);
        }
    }

    public function testCreateUserPersistsWithHashedPasswordAndAdminRole(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-create-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);
        $created = null;

        try {
            $csrf = $this->csrfToken($client);

            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => $csrf,
                'action' => 'create',
                'username' => 'admin-users-newbie',
                'password' => 's3cret-pass',
                'confirmation' => 's3cret-pass',
                'admin' => '1',
            ]);
            self::assertResponseRedirects();

            $created = $this->findUser('admin-users-newbie');
            self::assertInstanceOf(DashboardUser::class, $created);
            self::assertContains('ROLE_ADMIN', $created->getRoles());
            self::assertContains('ROLE_VIEWER', $created->getRoles());
            self::assertTrue($this->hasher()->isPasswordValid($created, 's3cret-pass'));

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-ok', 'créé');
        } finally {
            if ($created !== null) {
                $this->removeUser($created);
            }
            $this->removeUser($admin);
        }
    }

    public function testCreateRejectsDuplicateUsername(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-dupe-test', ['ROLE_ADMIN']);
        $existing = $this->persistUser('admin-users-dupe', ['ROLE_VIEWER']);
        $client->loginUser($admin);

        try {
            $csrf = $this->csrfToken($client);

            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => $csrf,
                'action' => 'create',
                'username' => 'admin-users-dupe',
                'password' => 'whatever-1',
                'confirmation' => 'whatever-1',
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-error', 'existe déjà');

            $em = static::getContainer()->get('doctrine')->getManager();
            self::assertCount(1, $em->getRepository(DashboardUser::class)->findBy(['username' => 'admin-users-dupe']));
        } finally {
            $this->removeUser($admin);
            $this->removeUser($existing);
        }
    }

    public function testCreateRejectsMismatchedConfirmation(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-mismatch-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);

        try {
            $csrf = $this->csrfToken($client);

            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => $csrf,
                'action' => 'create',
                'username' => 'admin-users-mismatch',
                'password' => 'one-password',
                'confirmation' => 'another-password',
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-error', 'ne correspondent pas');
            self::assertNull($this->findUser('admin-users-mismatch'));
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testChangePasswordUpdatesHash(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-pwd-test', ['ROLE_ADMIN']);
        $target = $this->persistUserWithPassword('admin-users-pwd-target', 'old-password');
        $client->loginUser($admin);

        try {
            $csrf = $this->csrfToken($client);

            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => $csrf,
                'action' => 'password',
                'id' => (string) $target->getId(),
                'password' => 'new-password',
                'confirmation' => 'new-password',
            ]);
            self::assertResponseRedirects();

            $updated = $this->findUser('admin-users-pwd-target');
            self::assertInstanceOf(DashboardUser::class, $updated);
            self::assertFalse($this->hasher()->isPasswordValid($updated, 'old-password'));
            self::assertTrue($this->hasher()->isPasswordValid($updated, 'new-password'));
        } finally {
            $this->removeUser($admin);
            $this->removeUser($target);
        }
    }

    public function testDeleteRemovesUserAndRevokesTrustedDevices(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-delete-test', ['ROLE_ADMIN']);
        $target = $this->persistUser('admin-users-delete-target', ['ROLE_VIEWER']);
        $client->loginUser($admin);

        $trustedDevices = static::getContainer()->get(TrustedDeviceService::class);
        $registered = $trustedDevices->register('admin-users-delete-target', 'test-device');
        $rawToken = $registered['token'];
        self::assertNotNull($trustedDevices->authenticateToken($rawToken));

        try {
            $csrf = $this->csrfToken($client);

            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => $csrf,
                'action' => 'delete',
                'id' => (string) $target->getId(),
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-ok', 'supprimé');

            self::assertNull($this->findUser('admin-users-delete-target'));
            self::assertNull($trustedDevices->authenticateToken($rawToken));
        } finally {
            $trustedDevices->revoke($registered['device']['id']);
            $this->removeUser($admin);
            $this->removeUser($target);
        }
    }

    public function testDeleteRefusesSelf(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-self-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);

        try {
            $csrf = $this->csrfToken($client);

            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => $csrf,
                'action' => 'delete',
                'id' => (string) $admin->getId(),
            ]);
            self::assertResponseRedirects();

            $client->followRedirect();
            self::assertSelectorTextContains('.admin-flash.is-error', 'votre propre compte');
            self::assertNotNull($this->findUser('admin-users-self-test'));
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testActionRejectsInvalidCsrfToken(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('admin-users-csrf-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);

        try {
            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => 'forged-token',
                'action' => 'create',
                'username' => 'admin-users-forged',
                'password' => 'whatever-1',
                'confirmation' => 'whatever-1',
            ]);

            // A forged token is rejected by the security layer, which answers
            // through the API entry point rather than the default 403 page.
            self::assertResponseStatusCodeSame(401);
            self::assertNull($this->findUser('admin-users-forged'));
        } finally {
            $this->removeUser($admin);
        }
    }

    public function testActionIsRefusedForViewer(): void
    {
        $client = static::createClient();
        $viewer = $this->persistUser('admin-users-viewer-post-test', ['ROLE_VIEWER']);
        $client->loginUser($viewer);

        try {
            $client->request('POST', '/ornithorynque/users', [
                '_csrf_token' => 'irrelevant',
                'action' => 'create',
                'username' => 'admin-users-viewer-forged',
                'password' => 'whatever-1',
                'confirmation' => 'whatever-1',
            ]);

            self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
            self::assertNull($this->findUser('admin-users-viewer-forged'));
        } finally {
            $this->removeUser($viewer);
        }
    }

    private function csrfToken($client): string
    {
        $crawler = $client->request('GET', '/ornithorynque/users');
        self::assertResponseIsSuccessful();

        return $crawler->filter('.admin-users-create input[name="_csrf_token"]')->attr('value');
    }

    private function hasher(): UserPasswordHasherInterface
    {
        return static::getContainer()->get(UserPasswordHasherInterface::class);
    }

    private function findUser(string $username): ?DashboardUser
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(DashboardUser::class)->findOneBy(['username' => $username]);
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

    private function persistUserWithPassword(string $username, string $password): DashboardUser
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $repository = $em->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => $username]) ?? new DashboardUser($username);
        $user->setPassword($this->hasher()->hashPassword($user, $password));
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
