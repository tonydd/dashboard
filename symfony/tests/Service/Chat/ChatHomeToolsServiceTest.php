<?php

namespace App\Tests\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatHomeToolsService;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\LocalTransportService;
use App\Service\NotificationRuleManager;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatHomeToolsServiceTest extends TestCase
{
    private function keyValues(array $values = []): KeyValueRepository
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            static fn (KeyValueKey $key): mixed => $values[$key->name] ?? null,
        );

        return $keyValues;
    }

    /**
     * Connexion mockée : chaque requête d'historique reçoit les lignes de sa
     * table (« FROM table »), les autres requêtes (rappels) restent vides.
     *
     * @param array<string, list<array<string, mixed>>> $rowsByTable
     */
    private function connection(array $rowsByTable = []): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql) use ($rowsByTable): array {
                foreach ($rowsByTable as $table => $rows) {
                    if (str_contains($sql, 'FROM '.$table.' ')) {
                        return $rows;
                    }
                }

                return [];
            },
        );

        return $connection;
    }

    private function service(
        KeyValueRepository $keyValues,
        ?Connection $connection = null,
        ?MockHttpClient $middlewareHttp = null,
    ): ChatHomeToolsService {
        $connection ??= $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $transport = new LocalTransportService(new MockHttpClient([]), $keyValues);
        $waste = new WasteCollectionService($keyValues, new NullLogger());
        $sources = new NotificationSources($keyValues, $transport, $waste);
        $middleware = new ChatMiddlewareClient($middlewareHttp ?? new MockHttpClient([]), 'http://127.0.0.1:8090', 'token');

        return new ChatHomeToolsService($keyValues, $transport, $waste, $sources, new NotificationRuleManager($connection, $sources), $connection, $middleware);
    }

    public function testDefinitionsExposeEveryToolIncludingRuleCreation(): void
    {
        $definitions = $this->service($this->keyValues())->definitions();

        $this->assertArrayHasKey('weather', $definitions);
        $this->assertArrayHasKey('room_temperature', $definitions);
        $this->assertArrayHasKey('solar_production', $definitions);
        $this->assertArrayHasKey('solar_forecast', $definitions);
        $this->assertArrayHasKey('fuel_prices', $definitions);
        $this->assertArrayHasKey('next_trains', $definitions);
        $this->assertArrayHasKey('waste_collections', $definitions);
        $this->assertArrayHasKey('reminders', $definitions);
        $this->assertArrayHasKey('measurements_history', $definitions);
        $this->assertStringContainsString('room_temperature', $definitions['measurements_history']);
        $this->assertArrayHasKey('create_notification_rule', $definitions);
        $this->assertArrayHasKey('product_search', $definitions);
        // La description de création de règle liste les sources mesurables.
        $this->assertStringContainsString('fuel', $definitions['create_notification_rule']);
        $this->assertStringContainsString('parameter requis parmi', $definitions['create_notification_rule']);
    }

    public function testUnknownToolFailsGracefully(): void
    {
        $outcome = $this->service($this->keyValues())->execute('does_not_exist', []);

        $this->assertFalse($outcome['ok']);
        $this->assertArrayHasKey('error', $outcome);
    }

    public function testWeatherReadsSnapshot(): void
    {
        $keyValues = $this->keyValues(['Weather' => ['temperatureCelsius' => 7.4, 'observedAt' => '2026-11-27T09:00:00+01:00']]);
        $outcome = $this->service($keyValues)->execute('weather', []);

        $this->assertTrue($outcome['ok']);
        $this->assertSame(7.4, $outcome['data']['temperatureCelsius']);
    }

    public function testWeatherUnavailableWithoutSnapshot(): void
    {
        $outcome = $this->service($this->keyValues())->execute('weather', []);

        $this->assertTrue($outcome['ok']);
        $this->assertFalse($outcome['data']['available']);
    }

    public function testRoomTemperatureFiltersByNameCaseInsensitively(): void
    {
        $keyValues = $this->keyValues(['Heating' => ['rooms' => [
            ['entityId' => 'salon', 'name' => 'Salon', 'temperature' => 20.5],
            ['entityId' => 'chambre', 'name' => 'Chambre', 'temperature' => 18.0],
        ]]]);
        $service = $this->service($keyValues);

        $outcome = $service->execute('room_temperature', ['room' => 'salon']);
        $this->assertTrue($outcome['ok']);
        $this->assertSame(20.5, $outcome['data']['temperature']);

        $outcome = $service->execute('room_temperature', []);
        $this->assertTrue($outcome['ok']);
        $this->assertCount(2, $outcome['data']['rooms']);

        $outcome = $service->execute('room_temperature', ['room' => 'cave']);
        $this->assertTrue($outcome['ok']);
        $this->assertFalse($outcome['data']['available']);
        $this->assertContains('Salon', $outcome['data']['knownRooms']);
    }

    public function testFuelPricesReadsEveryType(): void
    {
        $keyValues = $this->keyValues(['Fuel' => [
            'Gazole' => ['price' => 1.72, 'ts' => '2026-11-27T08:05:00+01:00'],
            'SP95-E10' => ['price' => 1.79, 'ts' => '2026-11-27T08:05:00+01:00'],
        ]]);
        $outcome = $this->service($keyValues)->execute('fuel_prices', []);

        $this->assertTrue($outcome['ok']);
        $this->assertSame(1.72, $outcome['data']['prices']['Gazole']['price']);
        $this->assertSame(1.79, $outcome['data']['prices']['SP95-E10']['price']);
    }

    public function testSolarForecastReadsForecastSnapshot(): void
    {
        $keyValues = $this->keyValues(['SolarForecast' => [
            'available' => true,
            'daily' => ['2026-11-27' => 12400],
            'peakWatts' => 3600,
            'peakHour' => '13h00',
            'ts' => '2026-11-27T06:25:00+01:00',
        ]]);
        $outcome = $this->service($keyValues)->execute('solar_forecast', []);

        $this->assertTrue($outcome['ok']);
        $this->assertSame(3600, $outcome['data']['peakWatts']);
        $this->assertSame('13h00', $outcome['data']['peakHour']);
    }

    public function testRemindersListsActiveOnesInLocalTime(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['title' => 'Sortir les poubelles', 'message' => 'Ménagères ce soir', 'next_due_at' => '2026-11-27 18:00:00'],
        ]);
        $outcome = $this->service($this->keyValues(), $connection)->execute('reminders', []);

        $this->assertTrue($outcome['ok']);
        $this->assertSame('Sortir les poubelles', $outcome['data']['reminders'][0]['title']);
        $this->assertMatchesRegularExpression('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/', $outcome['data']['reminders'][0]['nextDueAt']);
    }

    public function testCreateNotificationRuleValidatesThroughTheManager(): void
    {
        // Source inexistante : refusée par NotificationRuleManager::prepare.
        $outcome = $this->service($this->keyValues())->execute('create_notification_rule', [
            'name' => 'Test',
            'title' => 'Alerte',
            'message' => 'Seuil dépassé',
            'source' => 'does_not_exist',
            'operator' => 'lt',
            'threshold' => 1.75,
        ]);

        $this->assertFalse($outcome['ok']);
    }

    public function testCreateNotificationRulePersistsTheRule(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('insert')->willReturn(1);
        $connection->method('lastInsertId')->willReturn('12');
        $keyValues = $this->keyValues(['Fuel' => ['Gazole' => ['price' => 1.72]]]);

        $outcome = $this->service($keyValues, $connection)->execute('create_notification_rule', [
            'name' => 'Gazole pas cher',
            'title' => 'Carburant',
            'message' => 'Le gazole est descendu sous 1,75 €/L',
            'source' => 'fuel',
            'operator' => 'lt',
            'threshold' => 1.75,
            'parameter' => 'Gazole',
        ]);

        $this->assertTrue($outcome['ok']);
        $this->assertSame(12, $outcome['data']['id']);
        $this->assertSame('Gazole pas cher', $outcome['data']['name']);
    }

    public function testNextTrainsReportsUnavailableWithoutData(): void
    {
        $outcome = $this->service($this->keyValues())->execute('next_trains', []);

        $this->assertTrue($outcome['ok']);
        $this->assertFalse($outcome['data']['available']);
    }

    /**
     * product_search : les quatre appels middleware (métamoteur shopping,
     * catégorie SearXNG, site:fnac.com, site:darty.com) sont mockés ; les
     * produits sont fusionnés, dédupliqués par URL, ceux avec prix en tête.
     */
    public function testProductSearchCombinesLayersSortsPricesFirstAndReportsSiteErrors(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $url;
            if (str_contains($url, '/shopping?')) {
                return new MockResponse(json_encode([
                    'query' => 'perceuse',
                    'results' => [
                        ['site' => 'amazon.fr', 'title' => 'Perceuse Bosch', 'price' => 84.9, 'priceText' => '84,90 €', 'url' => 'https://www.amazon.fr/dp/B1'],
                        ['site' => 'amazon.fr', 'title' => 'Doublon', 'price' => 84.9, 'priceText' => '84,90 €', 'url' => 'https://www.amazon.fr/dp/B1'],
                    ],
                    'sites' => [
                        ['site' => 'amazon.fr', 'ok' => true, 'count' => 2],
                        ['site' => 'cdiscount.com', 'ok' => false, 'count' => 0, 'error' => 'anti-bot'],
                    ],
                ]));
            }
            if (str_contains($url, 'categories=shopping')) {
                return new MockResponse(json_encode(['results' => [
                    ['title' => 'Perceuse AliExpress', 'url' => 'https://fr.aliexpress.com/item/1.html', 'content' => '42,45€42,45€'],
                ]]));
            }
            if (str_contains($url, 'site%3Afnac.com') || str_contains($url, 'site:fnac.com')) {
                return new MockResponse(json_encode(['results' => [
                    ['title' => 'Perceuse Fnac', 'url' => 'https://www.fnac.com/p1', 'content' => 'Sans prix structuré'],
                ]]));
            }

            return new MockResponse(json_encode(['results' => [
                ['title' => 'Perceuse Darty', 'url' => 'https://www.darty.com/p1', 'content' => 'Extrait'],
            ]]));
        });

        $outcome = $this->service($this->keyValues(), middlewareHttp: $http)->execute('product_search', ['query' => 'perceuse']);

        $this->assertTrue($outcome['ok']);
        $this->assertTrue($outcome['data']['available']);
        $urls = array_column($outcome['data']['products'], 'url');
        $this->assertSame(['https://www.amazon.fr/dp/B1', 'https://fr.aliexpress.com/item/1.html', 'https://www.fnac.com/p1', 'https://www.darty.com/p1'], $urls, 'Produits avec prix d\'abord, doublon dédupliqué.');
        $this->assertSame('84,90 €', $outcome['data']['products'][0]['price']);
        $this->assertStringContainsString('42,45', $outcome['data']['products'][1]['price']);
        $this->assertNull($outcome['data']['products'][2]['price']);
        $this->assertContains('cdiscount.com indisponible', $outcome['data']['siteErrors']);
        // Quatre couches interrogées : métamoteur, catégorie shopping, fnac, darty.
        $this->assertCount(4, $requests);
    }

    public function testProductSearchAllLayersDownReportsUnavailable(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"detail":"boom"}', ['http_code' => 500]));

        $outcome = $this->service($this->keyValues(), middlewareHttp: $http)->execute('product_search', ['query' => 'perceuse']);

        $this->assertTrue($outcome['ok'], 'L\'outil ne doit jamais échouer : indisponibilité ≠ erreur.');
        $this->assertFalse($outcome['data']['available']);
        $this->assertNotEmpty($outcome['data']['siteErrors']);
    }

    public function testProductSearchEmptyQueryIsUnavailableNotError(): void
    {
        $outcome = $this->service($this->keyValues())->execute('product_search', ['query' => '  ']);

        $this->assertTrue($outcome['ok']);
        $this->assertFalse($outcome['data']['available']);
        $this->assertSame('requête vide', $outcome['data']['reason']);
    }

    public function testMeasurementsHistoryRejectsUnknownSource(): void
    {
        $outcome = $this->service($this->keyValues())->execute('measurements_history', ['source' => 'planetes']);

        $this->assertTrue($outcome['ok']);
        $this->assertFalse($outcome['data']['available']);
        $this->assertSame('source inconnue', $outcome['data']['reason']);
        $this->assertContains('solar_production', $outcome['data']['sources']);
    }

    public function testMeasurementsHistoryWithoutReadingsIsUnavailableNotError(): void
    {
        $outcome = $this->service($this->keyValues())->execute('measurements_history', ['source' => 'water_heater']);

        $this->assertTrue($outcome['ok']);
        $this->assertFalse($outcome['data']['available']);
        $this->assertSame('aucun relevé sur la période', $outcome['data']['reason']);
        $this->assertSame('water_heater', $outcome['data']['source']);
        $this->assertSame(7, $outcome['data']['days']);
    }

    public function testRoomTemperatureHistoryAggregatesOneRoomAndKeepsDailySeries(): void
    {
        $keyValues = $this->keyValues(['Heating' => ['rooms' => [
            ['entityId' => 'salon', 'name' => 'Salon', 'temperature' => 20.5],
            ['entityId' => 'chambre', 'name' => 'Chambre', 'temperature' => 18.0],
        ]]]);
        $connection = $this->connection(['heating_stat' => [
            ['entity_id' => 'salon', 'ts' => '2026-11-26 10:00:00', 'temperature' => 19.0, 'energy_kwh' => 10.0, 'hvac_action' => 'heating'],
            ['entity_id' => 'salon', 'ts' => '2026-11-26 20:00:00', 'temperature' => 21.0, 'energy_kwh' => 11.5, 'hvac_action' => 'idle'],
            ['entity_id' => 'salon', 'ts' => '2026-11-27 10:00:00', 'temperature' => 20.0, 'energy_kwh' => 11.5, 'hvac_action' => 'idle'],
            ['entity_id' => 'chambre', 'ts' => '2026-11-27 10:00:00', 'temperature' => 17.5, 'energy_kwh' => null, 'hvac_action' => 'idle'],
        ]]);

        $outcome = $this->service($keyValues, $connection)
            ->execute('measurements_history', ['source' => 'room_temperature', 'room' => 'salon']);

        $this->assertTrue($outcome['ok']);
        $data = $outcome['data'];
        $this->assertTrue($data['available']);
        $this->assertSame('room_temperature', $data['source']);
        $this->assertCount(1, $data['rooms']);
        $room = $data['rooms'][0];
        $this->assertSame('Salon', $room['name']);
        $this->assertSame(19.0, $room['minTemperature']);
        $this->assertSame(21.0, $room['maxTemperature']);
        $this->assertSame(20.0, $room['avgTemperature']);
        $this->assertSame(1.5, $room['consumedKwh']);
        $this->assertSame(33.3, $room['heatingPercent']);
        $this->assertCount(2, $room['daily']);
        $this->assertSame('26/11/2026', $room['daily'][0]['date']);
        $this->assertSame(20.0, $room['daily'][0]['avg']);
    }

    public function testRoomTemperatureHistoryOmitsDailySeriesForSeveralRoomsAndReportsUnknownRoom(): void
    {
        $keyValues = $this->keyValues(['Heating' => ['rooms' => [
            ['entityId' => 'salon', 'name' => 'Salon', 'temperature' => 20.5],
            ['entityId' => 'chambre', 'name' => 'Chambre', 'temperature' => 18.0],
        ]]]);
        $connection = $this->connection(['heating_stat' => [
            ['entity_id' => 'salon', 'ts' => '2026-11-27 10:00:00', 'temperature' => 20.0, 'energy_kwh' => null, 'hvac_action' => 'idle'],
            ['entity_id' => 'chambre', 'ts' => '2026-11-27 10:00:00', 'temperature' => 17.5, 'energy_kwh' => null, 'hvac_action' => 'idle'],
        ]]);
        $service = $this->service($keyValues, $connection);

        $data = $service->execute('measurements_history', ['source' => 'room_temperature'])['data'];
        $this->assertTrue($data['available']);
        $this->assertCount(2, $data['rooms']);
        $this->assertArrayNotHasKey('daily', $data['rooms'][0]);

        $data = $service->execute('measurements_history', ['source' => 'room_temperature', 'room' => 'cave'])['data'];
        $this->assertFalse($data['available']);
        $this->assertContains('Salon', $data['knownRooms']);
    }

    public function testSolarHistoryIntegratesPowerIntoCumulativeKwhPerDay(): void
    {
        $connection = $this->connection(['solar_stat' => [
            ['ts' => '2026-11-27 09:00:00', 'production' => 1000.0],
            ['ts' => '2026-11-27 09:20:00', 'production' => 2000.0],
            ['ts' => '2026-11-27 09:40:00', 'production' => 0.0],
        ]]);

        $data = $this->service($this->keyValues(), $connection)
            ->execute('measurements_history', ['source' => 'solar_production', 'days' => 7])['data'];

        $this->assertTrue($data['available']);
        // 2 kW pendant les 20 min qui séparent les deux paliers.
        $this->assertSame(0.67, $data['totalKwh']);
        $this->assertSame(2000.0, $data['peakWatts']);
        $this->assertSame([['date' => '27/11/2026', 'kwh' => 0.67]], $data['daily']);
        $this->assertSame(0.0, $data['lastReading']['productionWatts']);
    }

    public function testWaterHeaterHistoryReportsTemperaturesAndCumulativeConsumption(): void
    {
        $connection = $this->connection(['water_heater_stat' => [
            ['ts' => '2026-11-26 06:00:00', 'wh' => 1000, 'available40_degrees' => 3, 'heating_state' => 1, 'water_temperature' => 48.0, 'absence_mode' => 0],
            ['ts' => '2026-11-27 06:00:00', 'wh' => 2500, 'available40_degrees' => 2, 'heating_state' => 0, 'water_temperature' => 62.0, 'absence_mode' => 0],
            // Compteur remis à zéro : aucune consommation négative.
            ['ts' => '2026-11-27 12:00:00', 'wh' => 200, 'available40_degrees' => 3, 'heating_state' => 0, 'water_temperature' => 55.5, 'absence_mode' => 1],
        ]]);

        $data = $this->service($this->keyValues(), $connection)
            ->execute('measurements_history', ['source' => 'water_heater'])['data'];

        $this->assertTrue($data['available']);
        $this->assertSame(48.0, $data['minWaterTemperature']);
        $this->assertSame(62.0, $data['maxWaterTemperature']);
        $this->assertSame(55.2, $data['avgWaterTemperature']);
        $this->assertSame(1.5, $data['consumedKwh']);
        $this->assertSame(3, $data['readings']);
        $this->assertSame(55.5, $data['lastReading']['waterTemperature']);
        $this->assertSame(3, $data['lastReading']['available40Degrees']);
        $this->assertTrue($data['lastReading']['absenceMode']);
    }

    public function testWaterHeaterHistorySeedsConsumptionWithThePreviousReading(): void
    {
        // Une fenêtre qui ne contient qu'un relevé garde une consommation juste
        // grâce au dernier relevé antérieur (compteur cumulatif).
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['ts' => '2026-12-07 08:00:00', 'wh' => 2500, 'available40_degrees' => 3, 'heating_state' => 0, 'water_temperature' => 50.0, 'absence_mode' => 0],
        ]);
        $connection->method('fetchAssociative')->willReturn(['wh' => 2000]);

        $data = $this->service($this->keyValues(), $connection)
            ->execute('measurements_history', ['source' => 'water_heater'])['data'];

        $this->assertTrue($data['available']);
        $this->assertSame(0.5, $data['consumedKwh']);
    }

    public function testSolarHistoryIgnoresCollectorGaps(): void
    {
        // Une semaine sans relevé ne doit pas être comptée comme de la production.
        $connection = $this->connection(['solar_stat' => [
            ['ts' => '2026-11-20 10:00:00', 'production' => 1500.0],
            ['ts' => '2026-11-27 10:00:00', 'production' => 1500.0],
        ]]);

        $data = $this->service($this->keyValues(), $connection)
            ->execute('measurements_history', ['source' => 'solar_production', 'days' => 30])['data'];

        $this->assertTrue($data['available']);
        $this->assertSame(0.0, $data['totalKwh']);
        $this->assertSame(1500.0, $data['peakWatts']);
    }

    public function testFuelHistoryReportsFirstLastAndRangePerFuel(): void
    {
        $connection = $this->connection(['fuel_stat' => [
            ['ts' => '2026-11-26 08:00:00', 'type' => 'B7', 'price' => 1.75],
            ['ts' => '2026-11-27 08:00:00', 'type' => 'B7', 'price' => 1.68],
            ['ts' => '2026-11-27 08:00:00', 'type' => 'E10', 'price' => 1.79],
        ]]);

        $data = $this->service($this->keyValues(), $connection)
            ->execute('measurements_history', ['source' => 'fuel_prices'])['data'];

        $this->assertTrue($data['available']);
        $this->assertSame('Gazole', $data['fuels'][0]['fuel']);
        $this->assertSame(1.75, $data['fuels'][0]['firstPrice']);
        $this->assertSame(1.68, $data['fuels'][0]['lastPrice']);
        $this->assertSame(1.68, $data['fuels'][0]['minPrice']);
        $this->assertSame(1.75, $data['fuels'][0]['maxPrice']);
        $this->assertSame('SP95E10', $data['fuels'][1]['fuel']);
    }

    public function testMeasurementsHistoryClampsTheWindowToThirtyDays(): void
    {
        $since = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$since): array {
                $since = $params[0] ?? null;

                return [];
            },
        );

        $data = $this->service($this->keyValues(), $connection)
            ->execute('measurements_history', ['source' => 'solar_production', 'days' => 999])['data'];

        $this->assertSame(30, $data['days']);
        $this->assertIsString($since);
        $this->assertGreaterThanOrEqual(29, (int) (new \DateTimeImmutable())->diff(new \DateTimeImmutable($since))->format('%a'));
    }
}
