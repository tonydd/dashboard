<?php

namespace App\Tests\Service\Solar;

use App\Entity\SolarStat;
use App\Service\Solar\SolarDailyEnergy;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Test d'intégration de solar_stat sur une base jetable créée à partir des
 * paramètres doctrine de la base de dev (même motif que
 * tests/Repository/NotificationSchemaTest.php).
 */
final class SolarDailyEnergyTest extends KernelTestCase
{
    private const TZ = 'Europe/Paris';

    /** @var array<string, mixed> */
    private array $adminParams = [];

    private string $database = '';

    protected function setUp(): void
    {
        self::bootKernel();
        $existing = self::getContainer()->get('doctrine')->getManager();
        $params = $existing->getConnection()->getParams();
        unset($params['dbname'], $params['url']);
        $this->adminParams = $params;
        $this->database = 'solar_daily_energy_test_'.bin2hex(random_bytes(6));
        $admin = DriverManager::getConnection($this->adminParams);
        $admin->createSchemaManager()->createDatabase($this->database);
        $admin->close();

        $params['dbname'] = $this->database;
        $connection = DriverManager::getConnection($params);
        $manager = new EntityManager($connection, $existing->getConfiguration());
        (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(SolarStat::class)]);
    }

    protected function tearDown(): void
    {
        if ($this->database !== '') {
            $admin = DriverManager::getConnection($this->adminParams);
            $admin->createSchemaManager()->dropDatabase($this->database);
            $admin->close();
        }
        parent::tearDown();
    }

    /** @param list<array{0: string, 1: float}> $samples couplets [ts UTC 'Y-m-d H:i:s', production W] */
    private function connection(array $samples): \Doctrine\DBAL\Connection
    {
        $params = $this->adminParams;
        $params['dbname'] = $this->database;
        $connection = DriverManager::getConnection($params);
        foreach ($samples as [$ts, $production]) {
            $connection->executeStatement(
                'INSERT INTO solar_stat (ts, production) VALUES (?, ?)',
                [$ts, $production],
            );
        }

        return $connection;
    }

    private function service(\Doctrine\DBAL\Connection $connection): SolarDailyEnergy
    {
        return new SolarDailyEnergy($connection, self::TZ);
    }

    private function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone(self::TZ));
    }

    public function testConstantPowerIntegratesToKwh(): void
    {
        // 1000 W toutes les 5 min de 10:00 à 11:00 UTC (12 intervalles de 300 s).
        $samples = [];
        for ($minutes = 0; $minutes <= 60; $minutes += 5) {
            $samples[] = [gmdate('Y-m-d H:i:s', strtotime('2026-12-10 10:00:00 UTC') + $minutes * 60), 1000.0];
        }
        $totals = $this->service($this->connection($samples))->dailyTotals($this->day('2026-12-10'), $this->day('2026-12-10'));

        $this->assertArrayHasKey('2026-12-10', $totals);
        $this->assertEqualsWithDelta(1.0, $totals['2026-12-10'], 0.02);
    }

    public function testDedupeMergedSamplesUseBackwardInterval(): void
    {
        // Fusion de doublons : la ligne 10:00 couvre [10:00, 10:30] à 800 W → 0.4 kWh.
        $samples = [
            ['2026-12-10 10:00:00', 800.0],
            ['2026-12-10 10:30:00', 800.0],
        ];
        $totals = $this->service($this->connection($samples))->dailyTotals($this->day('2026-12-10'), $this->day('2026-12-10'));

        $this->assertEqualsWithDelta(0.4, $totals['2026-12-10'], 0.001);
    }

    public function testGapBeyondMaxIntervalContributesNothing(): void
    {
        // Trou de 45 min : l'intervalle 10:00 → 10:45 est inconnu, rien n'est compté.
        $samples = [
            ['2026-12-10 10:00:00', 500.0],
            ['2026-12-10 10:45:00', 1000.0],
        ];
        $totals = $this->service($this->connection($samples))->dailyTotals($this->day('2026-12-10'), $this->day('2026-12-10'));

        $this->assertSame([], $totals);
    }

    public function testNightGapIsNotCountedAcrossDays(): void
    {
        // Dernier point du soir puis premier point du matin : trou nocturne ignoré.
        // 16:50/16:55 UTC = 17:50/17:55 heure de Paris le 10 décembre.
        $samples = [
            ['2026-12-10 16:50:00', 100.0],
            ['2026-12-10 16:55:00', 100.0],
            ['2026-12-11 06:00:00', 0.0],
        ];
        $totals = $this->service($this->connection($samples))->dailyTotals($this->day('2026-12-10'), $this->day('2026-12-11'));

        // Seul l'intervalle 16:50 → 16:55 compte : 100 W × 300 s = 0.0083 kWh.
        $this->assertSame(['2026-12-10' => 0.008], $totals);
    }

    public function testDstDayBucketsByParisDay(): void
    {
        // 2026-03-29 : passage à l'heure d'été en Europe/Paris (02:00 → 03:00).
        // 1000 W toutes les 5 min de 09:00 à 12:00 UTC → 3,0 kWh sur le jour de Paris.
        $samples = [];
        for ($minutes = 0; $minutes <= 180; $minutes += 5) {
            $samples[] = [gmdate('Y-m-d H:i:s', strtotime('2026-03-29 09:00:00 UTC') + $minutes * 60), 1000.0];
        }
        $totals = $this->service($this->connection($samples))->dailyTotals($this->day('2026-03-29'), $this->day('2026-03-29'));

        $this->assertArrayHasKey('2026-03-29', $totals);
        $this->assertEqualsWithDelta(3.0, $totals['2026-03-29'], 0.02);
    }

    public function testObservedDayReturnsNullWithoutSamples(): void
    {
        // Une seule ligne ne couvre aucun intervalle arrière → journée sans énergie imputable.
        $service = $this->service($this->connection([
            ['2026-12-10 10:00:00', 500.0],
            ['2026-12-10 10:05:00', 500.0],
        ]));

        $this->assertNull($service->observedDay($this->day('2026-12-09')));
        $this->assertNotNull($service->observedDay($this->day('2026-12-10')));
    }

    public function testRangeAboveMaxDaysIsRejected(): void
    {
        $service = $this->service($this->connection([]));

        $this->expectException(\InvalidArgumentException::class);
        $service->dailyTotals($this->day('2026-11-01'), $this->day('2026-12-12')); // 41 jours
    }
}