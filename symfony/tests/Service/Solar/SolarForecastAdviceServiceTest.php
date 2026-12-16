<?php

namespace App\Tests\Service\Solar;

use App\Entity\SolarStat;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Repository\SolarStatRepository;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\DashboardFeedService;
use App\Service\Solar\SolarCapacityResolver;
use App\Service\Solar\SolarDailyEnergy;
use App\Service\Solar\SolarForecastAdviceService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Test d'orchestration : vraie DashboardFeedService + vrai ChatMiddlewareClient
 * branchés sur un MockHttpClient routé par URL, vrai SolarDailyEnergy sur une
 * base jetable (motif NotificationSchemaTest), KeyValueRepository et
 * SolarStatRepository mockés.
 */
final class SolarForecastAdviceServiceTest extends KernelTestCase
{
    private const TZ = 'Europe/Paris';

    private const WEATHER_URL = 'https://api.openweathermap.org/data/3.0/onecall';

    private const MIDDLEWARE_URL = 'http://middleware.test';

    /** @var array<string, mixed> */
    private array $adminParams = [];

    private string $database = '';

    private Connection $connection;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        self::bootKernel();
        $existing = self::getContainer()->get('doctrine')->getManager();
        $params = $existing->getConnection()->getParams();
        unset($params['dbname'], $params['url']);
        $this->adminParams = $params;
        $this->database = 'solar_advice_test_'.bin2hex(random_bytes(6));
        $admin = DriverManager::getConnection($this->adminParams);
        $admin->createSchemaManager()->createDatabase($this->database);
        $admin->close();

        $params['dbname'] = $this->database;
        $this->connection = DriverManager::getConnection($params);
        $manager = new EntityManager($this->connection, $existing->getConfiguration());
        (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(SolarStat::class)]);

        $this->today = new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
    }

    protected function tearDown(): void
    {
        if ($this->database !== '') {
            $this->connection->close();
            $admin = DriverManager::getConnection($this->adminParams);
            $admin->createSchemaManager()->dropDatabase($this->database);
            $admin->close();
            $this->database = '';
        }
        parent::tearDown();
    }

    /** Échantillons synthétiques : $watts toutes les 5 min de 10:00 à 14:00 UTC → 4 kWh. */
    private function seedDay(string $dateStr, float $watts = 1000.0): void
    {
        $start = strtotime($dateStr.' 10:00:00 UTC');
        for ($minutes = 0; $minutes <= 240; $minutes += 5) {
            $this->connection->executeStatement(
                'INSERT INTO solar_stat (ts, production) VALUES (?, ?)',
                [gmdate('Y-m-d H:i:s', $start + $minutes * 60), $watts],
            );
        }
    }

    /** 14 jours d'historique (4 kWh/jour) + un jour l'an dernier. */
    private function seedHistory(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            $this->seedDay($this->today->modify('-'.$i.' days')->format('Y-m-d'));
        }
        $this->seedDay($this->today->modify('-365 days')->format('Y-m-d'));
    }

    /**
     * Charge utile OpenWeatherMap One Call 3.0 minimale : 8 jours daily,
     * hourly couvrant chaque journée (lever 07:00 → coucher 17:00, Paris).
     */
    private function weatherFixture(float $clouds, float $pop): array
    {
        $daily = [];
        $hourly = [];
        for ($i = 0; $i < 8; $i++) {
            $midnight = $this->today->modify('+'.((int) $i).' days')->setTime(0, 0);
            $dt = $midnight->getTimestamp();
            $sunrise = $midnight->setTime(7, 0)->getTimestamp();
            $sunset = $midnight->setTime(17, 0)->getTimestamp();
            $daily[] = ['dt' => $dt, 'sunrise' => $sunrise, 'sunset' => $sunset, 'clouds' => $clouds * 100, 'pop' => $pop];
            for ($h = $sunrise + 3600; $h < $sunset; $h += 3600) {
                $hourly[] = ['dt' => $h, 'clouds' => $clouds * 100];
            }
        }

        return ['current' => ['temp' => 5], 'daily' => $daily, 'hourly' => $hourly];
    }

    private function llmAnswer(array $factors, string $comment = 'Ciel variable sur la période.'): string
    {
        return json_encode(['facteurs' => $factors, 'commentaire' => $comment], JSON_THROW_ON_ERROR);
    }

    /**
     * Routeur MockHttpClient complet : météo (fixture) + middleware
     * (réponse $llmContent, ou panne HTTP $llmStatus ≠ 200).
     */
    private function fullHttp(string $llmContent, float $clouds, float $pop, int $llmStatus): MockHttpClient
    {
        $weather = $this->weatherFixture($clouds, $pop);

        return new MockHttpClient(static function (string $method, string $url) use ($weather, $llmContent, $llmStatus): MockResponse {
            if (str_contains($url, 'openweathermap')) {
                return new MockResponse(json_encode($weather, JSON_THROW_ON_ERROR));
            }
            if (str_contains($url, '/v1/chat/completions')) {
                if ($llmStatus !== 200) {
                    return new MockResponse('', [], $llmStatus);
                }

                return new MockResponse(json_encode([
                    'choices' => [['message' => ['content' => $llmContent]]],
                ], JSON_THROW_ON_ERROR));
            }

            return new MockResponse('', [], 500);
        });
    }

    /** @param list<array{0: KeyValueKey, 1: mixed}> $written */
    private function service(MockHttpClient $http, array &$written): SolarForecastAdviceService
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);
        $keyValues->method('setValue')->willReturnCallback(
            static function (KeyValueKey $key, mixed $value) use (&$written): void {
                $written[] = [$key, $value];
            },
        );
        $solarStats = $this->createMock(SolarStatRepository::class);
        $solarStats->method('findMaxProduction')->willReturn(4200.0);

        return new SolarForecastAdviceService(
            new DashboardFeedService($http, new NullLogger(), self::WEATHER_URL, 'test-key', '48.937446', '7.88427', 'metric', 'fr'),
            new SolarDailyEnergy($this->connection, self::TZ),
            new SolarCapacityResolver($solarStats, ''),
            $keyValues,
            new ChatMiddlewareClient($http, self::MIDDLEWARE_URL, 'test-token', new NullLogger()),
            new NullLogger(),
            self::TZ,
            '48.937446',
            '7.88427',
            35.0,
            0,
        );
    }

    /** @return list<string> les 4 dates à prévoir (aujourd'hui … +3) */
    private function forecastDates(): array
    {
        $dates = [];
        for ($i = 0; $i < 4; $i++) {
            $dates[] = $this->today->modify('+'.$i.' days')->format('Y-m-d');
        }

        return $dates;
    }

    public function testValidLlmFactorsProduceLlmSource(): void
    {
        $this->seedHistory();
        $dates = $this->forecastDates();
        $factors = [$dates[0] => 0.9, $dates[1] => 1.1, $dates[2] => 1.0, $dates[3] => 1.2];
        $written = [];
        $service = $this->service($this->fullHttp($this->llmAnswer($factors), 0.5, 0.2, 200), $written);

        $payload = $service->update();

        $this->assertNotNull($payload);
        $this->assertTrue($payload['available']);
        $this->assertSame('llm', $payload['source']);
        $this->assertSame('local', $payload['model']);
        $this->assertCount(4, $payload['days']);
        foreach ($payload['days'] as $index => $day) {
            $this->assertSame($dates[$index], $day['date']);
            $this->assertSame(round($day['baselineKwh'] * $day['factor'], 1), $day['kwh']);
        }
        $this->assertSame(0.9, $payload['days'][0]['factor']);
        $this->assertSame(1.2, $payload['days'][3]['factor']);
        $this->assertTrue($payload['llm']['ok']);
        $this->assertSame('Ciel variable sur la période.', $payload['comment']);
        $this->assertArrayHasKey('yesterday', $payload);
        $this->assertSame($this->today->modify('-1 day')->format('Y-m-d'), $payload['yesterday']['date']);
        $this->assertCount(14, $payload['history']);
        $this->assertCount(1, $payload['lastYear']);
        $this->assertGreaterThanOrEqual(0.35, $payload['params']['prClear']);
        $this->assertLessThanOrEqual(1.0, $payload['params']['prClear']);
        $this->assertSame(4.25, $payload['params']['kwp']);
        $this->assertSame(KeyValueKey::SolarForecastAdvice, $written[0][0]);
    }

    public function testFactorOutOfRangeIsRejectedWholesale(): void
    {
        $this->seedHistory();
        $dates = $this->forecastDates();
        $factors = [$dates[0] => 2.0, $dates[1] => 1.0, $dates[2] => 1.0, $dates[3] => 1.0];
        $written = [];
        $service = $this->service($this->fullHttp($this->llmAnswer($factors), 0.5, 0.2, 200), $written);

        $payload = $service->update();

        $this->assertNotNull($payload);
        $this->assertTrue($payload['available']);
        $this->assertSame('baseline_llm_rejected', $payload['source']);
        $this->assertFalse($payload['llm']['ok']);
        $this->assertNotEmpty($payload['llm']['error']);
        foreach ($payload['days'] as $day) {
            $this->assertNull($day['factor']);
            $this->assertSame($day['baselineKwh'], $day['kwh']);
        }
    }

    public function testProseAnswerIsRejected(): void
    {
        $this->seedHistory();
        $written = [];
        $service = $this->service($this->fullHttp('Je pense que la production sera élevée demain.', 0.5, 0.2, 200), $written);

        $payload = $service->update();

        $this->assertNotNull($payload);
        $this->assertSame('baseline_llm_rejected', $payload['source']);
        $this->assertFalse($payload['llm']['ok']);
        $this->assertNotEmpty($payload['llm']['error']);
        $this->assertSame('', $payload['comment']);
    }

    public function testMiddlewareUnavailableFallsBackToBaseline(): void
    {
        $this->seedHistory();
        $written = [];
        $service = $this->service($this->fullHttp('', 0.5, 0.2, 503), $written);

        $payload = $service->update(); // aucune exception attendue

        $this->assertNotNull($payload);
        $this->assertTrue($payload['available']);
        $this->assertSame('baseline', $payload['source']);
        $this->assertFalse($payload['llm']['ok']);
        $this->assertNotEmpty($payload['llm']['error']);
    }

    public function testWeatherUnavailableStoresUnavailablePayload(): void
    {
        $this->seedHistory();
        $written = [];
        // Météo en panne : le routeur renvoie 500 pour openweathermap.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', [], 500));
        $service = $this->service($http, $written);

        $payload = $service->update();

        $this->assertNull($payload);
        $this->assertCount(1, $written);
        $stored = $written[0][1];
        $this->assertFalse($stored['available']);
        $this->assertSame('none', $stored['source']);
        $this->assertSame('weather', $stored['error']);
        $this->assertArrayNotHasKey('days', $stored);
    }

    public function testWeatherAlreadyUnavailableIsNotRewritten(): void
    {
        $written = [];
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', [], 500));
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(['available' => false, 'source' => 'none', 'error' => 'weather']);
        $keyValues->expects($this->never())->method('setValue');
        $solarStats = $this->createMock(SolarStatRepository::class);
        $solarStats->method('findMaxProduction')->willReturn(4200.0);
        $service = new SolarForecastAdviceService(
            new DashboardFeedService($http, new NullLogger(), self::WEATHER_URL, 'test-key', '48.937446', '7.88427', 'metric', 'fr'),
            new SolarDailyEnergy($this->connection, self::TZ),
            new SolarCapacityResolver($solarStats, ''),
            $keyValues,
            new ChatMiddlewareClient($http, self::MIDDLEWARE_URL, 'test-token', new NullLogger()),
            new NullLogger(),
            self::TZ,
            '48.937446',
            '7.88427',
            35.0,
            0,
        );

        $this->assertNull($service->update());
        $this->assertSame([], $written);
    }

    public function testKwhNeverExceedsClearSkyCeiling(): void
    {
        // Historique très productif : PR_clear sature à sa borne haute (1.00),
        // donc baseline ≈ ciel clair et le facteur 1.4 ne peut être écrasé
        // que par le plafond clearSky × 1.05.
        for ($i = 1; $i <= 14; $i++) {
            $this->seedDay($this->today->modify('-'.$i.' days')->format('Y-m-d'), 4000.0);
        }
        $dates = $this->forecastDates();
        $factors = array_fill_keys($dates, 1.4);
        $written = [];
        $service = $this->service($this->fullHttp($this->llmAnswer($factors), 0.0, 0.0, 200), $written);

        $payload = $service->update();

        $this->assertSame('llm', $payload['source']);
        foreach ($payload['days'] as $day) {
            $this->assertLessThanOrEqual($day['clearSkyKwh'] * 1.05 + 0.05, $day['kwh']);
            $this->assertGreaterThanOrEqual(0.0, $day['kwh']);
        }
    }
}