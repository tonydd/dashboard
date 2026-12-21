<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SolarForecastAdviceControllerTest extends WebTestCase
{
    public function testAdviceRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/solar/forecast/advice');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAdviceReturnsEmptyPayloadWhenNeverComputed(): void
    {
        $client = static::createClient();
        static::getContainer()->get(KeyValueRepository::class)->removeByKey(KeyValueKey::SolarForecastAdvice);
        $client->loginUser($this->persistViewer('solar-advice-empty-test'));

        $client->request('GET', '/api/solar/forecast/advice');

        self::assertResponseIsSuccessful();
        self::assertSame('[]', $client->getResponse()->getContent());
    }

    public function testAdviceReturnsStoredPayloadForViewer(): void
    {
        $client = static::createClient();
        $keyValues = static::getContainer()->get(KeyValueRepository::class);
        $keyValues->setValue(KeyValueKey::SolarForecastAdvice, [
            'ts' => '2026-12-16T04:45:11+01:00',
            'available' => true,
            'source' => 'baseline',
            'model' => 'local',
            'comment' => '',
            'params' => ['kwp' => 4.25, 'tilt' => 35.0, 'azimuth' => 0, 'prClear' => 0.7, 'historyDays' => 14],
            'days' => [
                ['date' => '2026-12-16', 'kwh' => 4.2, 'baselineKwh' => 4.2, 'clearSkyKwh' => 14.8, 'clouds' => 0.5, 'pop' => 0.2, 'factor' => null],
                ['date' => '2026-12-17', 'kwh' => 3.9, 'baselineKwh' => 3.9, 'clearSkyKwh' => 14.7, 'clouds' => 0.6, 'pop' => 0.1, 'factor' => null],
                ['date' => '2026-12-18', 'kwh' => 4.4, 'baselineKwh' => 4.4, 'clearSkyKwh' => 14.6, 'clouds' => 0.4, 'pop' => 0.0, 'factor' => null],
                ['date' => '2026-12-19', 'kwh' => 4.1, 'baselineKwh' => 4.1, 'clearSkyKwh' => 14.5, 'clouds' => 0.5, 'pop' => 0.2, 'factor' => null],
            ],
            'yesterday' => ['date' => '2026-12-15', 'kwh' => 5.4, 'clearSkyKwh' => 14.9],
            'history' => [],
            'lastYear' => [],
            'llm' => ['attempted' => true, 'ok' => false, 'durationMs' => 0, 'error' => 'Middleware LLM injoignable.'],
        ]);
        $client->loginUser($this->persistViewer('solar-advice-payload-test'));

        $client->request('GET', '/api/solar/forecast/advice');

        self::assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data['available']);
        self::assertCount(4, $data['days']);
        self::assertSame('2026-12-15', $data['yesterday']['date']);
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

    public function testTabletShowsForecastAdviceLines(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer('solar-advice-tablet-test'));
        $keyValues = static::getContainer()->get(KeyValueRepository::class);

        $paris = new \DateTimeZone('Europe/Paris');
        $today = (new \DateTimeImmutable('now', $paris))->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable('now', $paris))->modify('-1 day')->format('Y-m-d');
        $payload = [
            'ts' => '2026-12-16T04:45:11+01:00',
            'available' => true,
            'source' => 'llm',
            'model' => 'local',
            'comment' => '',
            'params' => ['kwp' => 4.25, 'tilt' => 35.0, 'azimuth' => 0, 'prClear' => 0.7, 'historyDays' => 14],
            'days' => [
                ['date' => $today, 'kwh' => 4.2, 'baselineKwh' => 3.9, 'clearSkyKwh' => 14.8, 'clouds' => 0.5, 'pop' => 0.2, 'factor' => 1.08],
            ],
            'yesterday' => ['date' => $yesterday, 'kwh' => 5.4, 'clearSkyKwh' => 14.9],
            'history' => [],
            'lastYear' => [],
            'llm' => ['attempted' => true, 'ok' => true, 'durationMs' => 42310, 'error' => null],
        ];

        // Source LLM : les deux lignes, sans mention « modèle physique ».
        $keyValues->setValue(KeyValueKey::SolarForecastAdvice, $payload);
        $client->request('GET', '/tablet');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-solar-today]', 'prévu ce jour 4,2');
        self::assertSelectorTextNotContains('[data-solar-today]', 'modèle physique');
        self::assertSelectorTextContains('[data-solar-yesterday]', '5,4 kWh');
        // Contrat du widget : le hook de production solaire reste présent.
        self::assertSelectorExists('[data-widget="solar"] [data-solar-production]');

        // La mention « modèle physique » est ajoutée par le renderer JS après
        // le fetch de l'API ; le HTML initial ne la contient pas.
        $payload['source'] = 'baseline';
        $keyValues->setValue(KeyValueKey::SolarForecastAdvice, $payload);
        $client->request('GET', '/api/solar/forecast/advice');
        self::assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('baseline', $data['source']);
    }
}