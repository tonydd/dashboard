<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\TrustedDeviceService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;

final class TrustedDeviceControllerTest extends WebTestCase
{
    public function testTrustedDevicesPageRendersLoginForAnonymousUsers(): void
    {
        $client = static::createClient();
        $client->request('GET', '/trusted-devices');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#dashboard-login');
    }

    public function testTrustedDevicesPageRequiresAdminRole(): void
    {
        $client = static::createClient();
        $viewer = $this->persistUser('trusted-viewer-role-test', ['ROLE_VIEWER']);
        $client->loginUser($viewer);

        try {
            $client->request('GET', '/trusted-devices');

            self::assertResponseStatusCodeSame(403);
        } finally {
            $this->removeUser($viewer);
        }
    }

    public function testTrustedDeviceCookieAuthenticatesWithoutSession(): void
    {
        $client = static::createClient();
        $user = $this->persistUser('trusted-viewer-test', ['ROLE_VIEWER']);

        $trustedDevices = static::getContainer()->get(TrustedDeviceService::class);
        $registered = $trustedDevices->register($user->getUserIdentifier(), 'Tablette cuisine');

        try {
            $client->getCookieJar()->set(
                new BrowserCookie(TrustedDeviceService::COOKIE_NAME, $registered['token'])
            );

            $client->request('GET', '/api/session');

            self::assertResponseIsSuccessful();
            $data = json_decode($client->getResponse()->getContent(), true);
            self::assertTrue($data['authenticated']);
        } finally {
            $trustedDevices->revoke($registered['device']['id']);
            $this->removeUser($user);
        }
    }

    public function testAdminCanTrustAndRevokeDevice(): void
    {
        $client = static::createClient();
        $admin = $this->persistUser('trusted-admin-test', ['ROLE_ADMIN']);
        $client->loginUser($admin);

        $trustedDevices = static::getContainer()->get(TrustedDeviceService::class);

        try {
            $crawler = $client->request('GET', '/trusted-devices');
            self::assertResponseIsSuccessful();

            $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
            $client->request('POST', '/trusted-devices', [
                'action' => 'trust',
                'name' => 'Tablette Test',
                '_csrf_token' => $csrfToken,
            ]);

            self::assertResponseRedirects('/trusted-devices');
            $devices = static::getContainer()->get(TrustedDeviceService::class)->list();
            $matching = array_values(array_filter(
                $devices,
                static fn (array $d): bool => $d['name'] === 'Tablette Test' && $d['username'] === 'trusted-admin-test'
            ));
            self::assertCount(1, $matching);

            $client->request('POST', '/trusted-devices', [
                'action' => 'revoke',
                'id' => $matching[0]['id'],
                '_csrf_token' => $csrfToken,
            ]);
            self::assertResponseRedirects('/trusted-devices');
            self::assertEmpty(array_filter(
                static::getContainer()->get(TrustedDeviceService::class)->list(),
                static fn (array $d): bool => $d['id'] === $matching[0]['id']
            ));
        } finally {
            $cleanupService = static::getContainer()->get(TrustedDeviceService::class);
            foreach ($cleanupService->list() as $device) {
                if ($device['username'] === 'trusted-admin-test') {
                    $cleanupService->revoke($device['id']);
                }
            }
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
