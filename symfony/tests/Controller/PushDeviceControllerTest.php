<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Repository\PushDeviceRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PushDeviceControllerTest extends WebTestCase
{
    public function testAnonymousApiAndPage(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/push/device');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/api/push/send');
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', '/api/push/reminders');
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', '/api/push/rules');
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', '/notifications');
        self::assertSelectorExists('#dashboard-login');
        $client->request('GET', '/notification-detail');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-notification-detail]');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
    }

    public function testViewerCannotAdministerDevicesAndMutationRequiresCsrf(): void
    {
        $client = static::createClient();
        $manager = static::getContainer()->get('doctrine')->getManager();
        $user = (new DashboardUser('push-test-'.bin2hex(random_bytes(6))))->setPassword('unused');
        $manager->persist($user);
        $manager->flush();
        try {
            $client->loginUser($user);
            $client->request('GET', '/api/session');
            $session = json_decode($client->getResponse()->getContent(), true);
            self::assertTrue($session['authenticated']);
            $client->request('GET', '/notifications');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-push-page]');
            self::assertSelectorNotExists('[data-push-device]');
            self::assertSelectorNotExists('[data-push-send]');
            self::assertSelectorNotExists('[data-rule-form]');
            $client->request('GET', '/api/push/device');
            self::assertResponseIsSuccessful();
            self::assertSame(['device' => null], json_decode($client->getResponse()->getContent(), true));
            $client->request('POST', '/api/push/device', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
            self::assertResponseStatusCodeSame(401);
            $client->request('POST', '/api/push/device', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $session['csrfToken']], content: '{');
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', '/api/push/device', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $session['csrfToken']], content: '{}');
            self::assertResponseStatusCodeSame(422);
            $client->request('PATCH', '/api/push/devices/1', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $session['csrfToken']], content: '{}');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/api/push/send', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $session['csrfToken']], content: '{}');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/api/push/reminders');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/api/push/sources');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/api/push/rules', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $session['csrfToken']], content: '{}');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/api/push/reminders', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $session['csrfToken']], content: '{}');
            self::assertResponseStatusCodeSame(403);
        } finally {
            $manager = static::getContainer()->get('doctrine')->getManager();
            $stored = $manager->getRepository(DashboardUser::class)->find($user->getId());
            if ($stored !== null) {
                $manager->remove($stored);
                $manager->flush();
            }

        }
    }

    public function testManualSendRequiresCsrfAndValidPayload(): void
    {
        $client = static::createClient();
        $manager = static::getContainer()->get('doctrine')->getManager();
        $user = (new DashboardUser('push-admin-test-'.bin2hex(random_bytes(6))))->setPassword('unused')->setRoles(['ROLE_ADMIN']);
        $manager->persist($user);
        $manager->flush();
        try {
            $client->loginUser($user);
            $devices = $this->createMock(PushDeviceRepository::class);
            $devices->method('findBy')->willReturn([]);
            static::getContainer()->set(PushDeviceRepository::class, $devices);
            $client->request('GET', '/notifications');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-push-send]');
            self::assertSelectorExists('[data-rule-form]');
            $client->request('GET', '/api/session');
            $token = json_decode($client->getResponse()->getContent(), true)['csrfToken'];
            $client->request('POST', '/api/push/send', content: '{}');
            self::assertResponseStatusCodeSame(401);
            $client->request('POST', '/api/push/reminders', content: '{}');
            self::assertResponseStatusCodeSame(401);
            $client->request('POST', '/api/push/rules', content: '{}');
            self::assertResponseStatusCodeSame(401);
            foreach ([['PUT', '/api/push/rules/1'], ['PATCH', '/api/push/rules/1/enabled'], ['DELETE', '/api/push/rules/1']] as [$method, $url]) {
                $client->request($method, $url, content: '{}');
                self::assertResponseStatusCodeSame(401);
            }
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token];
            $client->request('POST', '/api/push/reminders', server: $server, content: '{');
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', '/api/push/reminders', server: $server, content: '{}');
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', '/api/push/rules', server: $server, content: '{');
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', '/api/push/rules', server: $server, content: '{}');
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', '/api/push/send', server: $server, content: '{');
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', '/api/push/send', server: $server, content: '{}');
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', '/api/push/send', server: $server, content: '{"title":"Test","message":"Message"}');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/api/push/send', server: $server, content: json_encode(['message' => str_repeat('x', 4097)], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(413);
        } finally {
            $manager = static::getContainer()->get('doctrine')->getManager();
            $stored = $manager->getRepository(DashboardUser::class)->find($user->getId());
            if ($stored !== null) {
                $manager->remove($stored);
                $manager->flush();
            }
        }
    }
}
