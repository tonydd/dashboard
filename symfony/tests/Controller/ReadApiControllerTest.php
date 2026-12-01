<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReadApiControllerTest extends WebTestCase
{
    public function testDashboardIntegrationEndpointsReturnJsonForViewers(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('api-read-test'));

        foreach (['/api/fuel', '/api/solar', '/api/waterQuality', '/api/heating'] as $path) {
            $client->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('application/json', $client->getResponse()->headers->get('Content-Type') ?? '');
            self::assertIsArray(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        }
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
