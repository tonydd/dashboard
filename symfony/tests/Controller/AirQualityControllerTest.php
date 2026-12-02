<?php

namespace App\Tests\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AirQualityControllerTest extends WebTestCase
{
    public function testApiReturnsJsonForViewers(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('air-quality-controller-test'));

        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn([
                'score' => 8.5,
                'status' => 'Bonne qualité',
                'aqi' => 75,
                'updated_at' => '2026-12-02T18:00:00+00:00',
            ]);

        static::getContainer()->set(KeyValueRepository::class, $repository);
        $client->request('GET', '/api/airQuality');

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('application/json', $client->getResponse()->headers->get('Content-Type') ?? '');
        $data = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(8.5, $data['score']);
        self::assertSame('Bonne qualité', $data['status']);
    }

    public function testApiReturnsEmptyArrayWhenNoData(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('air-quality-controller-empty-test'));

        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn(null);

        static::getContainer()->set(KeyValueRepository::class, $repository);
        $client->request('GET', '/api/airQuality');

        self::assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertEmpty($data);
    }

    public function testApiRequiresAuthentication(): void
    {
        $client = static::createClient();

        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn(['score' => 8.5]);

        static::getContainer()->set(KeyValueRepository::class, $repository);

        $client->request('GET', '/api/airQuality');
        self::assertResponseStatusCodeSame(401);
    }

    private function persistViewer(string $username): object
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => $username]) ?? new DashboardUser($username);

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
