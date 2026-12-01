<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CatalogControllerTest extends WebTestCase
{
    public function testCatalogReadEndpointsReturnJsonForViewers(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer());

        foreach ([
            '/api/ingredients',
            '/api/ingredients?page=1',
            '/api/ingredients/autocomplete?term=',
            '/api/units',
            '/api/units/autocomplete?term=',
            '/api/tags',
            '/api/recipes/latest',
            '/api/recipes/autocomplete?term=test',
        ] as $path) {
            $client->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('application/json', $client->getResponse()->headers->get('Content-Type') ?? '');
            self::assertIsArray(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
            if ($path === '/api/ingredients?page=1') {
                self::assertNotNull($client->getResponse()->headers->get('X-Count'));
            }
        }
    }

    private function persistViewer(): DashboardUser
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => 'catalog-api-viewer']) ?? new DashboardUser('catalog-api-viewer');

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
