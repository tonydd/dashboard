<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Repository\KeyValueRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReadApiControllerTest extends WebTestCase
{
    public function testDashboardIntegrationEndpointsReturnJsonForViewers(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('api-read-test'));

        foreach (['/api/fuel', '/api/solar', '/api/waterQuality', '/api/heating', '/api/local/trains', '/api/local/waste'] as $path) {
            $client->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('application/json', $client->getResponse()->headers->get('Content-Type') ?? '');
            self::assertIsArray(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        }

    }

    public function testTabletRendersLocalWidgetsForViewer(): void
    {
        $client = static::createClient();
        $viewer = $this->persistViewer('tablet-local-info-test');
        static::getContainer()->set(KeyValueRepository::class, $this->createMock(KeyValueRepository::class));
        $client->loginUser($viewer);
        $client->request('GET', '/tablet');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-widget="waste"] [data-waste-list]');
        self::assertSelectorExists('[data-widget="trains"] [data-trains-list]');
        self::assertSelectorExists('main.dashboard-stage[data-view="tablet"]');
        $content = $client->getResponse()->getContent();
        self::assertStringNotContainsString('tablet-background/image', $content);
        self::assertStringNotContainsString('background-image', $content);

        $client->request('GET', '/slideshow?name=cuisine');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main.dashboard-stage[data-view="slideshow"]');
        self::assertSelectorExists('[data-slideshow-image]');
    }

    private function persistViewer(string $username): DashboardUser
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => $username]) ?? new DashboardUser($username);

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
