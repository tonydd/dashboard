<?php

namespace App\Tests\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatHomeToolsService;
use App\Service\LocalTransportService;
use App\Service\NotificationRuleManager;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;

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

    private function service(KeyValueRepository $keyValues, ?Connection $connection = null): ChatHomeToolsService
    {
        $connection ??= $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $transport = new LocalTransportService(new MockHttpClient([]), $keyValues);
        $waste = new WasteCollectionService($keyValues, new NullLogger());
        $sources = new NotificationSources($keyValues, $transport, $waste);

        return new ChatHomeToolsService($keyValues, $transport, $waste, $sources, new NotificationRuleManager($connection, $sources), $connection);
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
        $this->assertArrayHasKey('create_notification_rule', $definitions);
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
}
