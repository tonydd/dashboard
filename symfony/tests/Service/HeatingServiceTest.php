<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\HeatingService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class HeatingServiceTest extends KernelTestCase
{
    public function testRecordStatesStoresRawSnapshotAndHeatingSummary(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var HeatingService $service */
        $service = $container->get(HeatingService::class);
        /** @var KeyValueRepository $keyValues */
        $keyValues = $container->get(KeyValueRepository::class);

        $service->recordStates([
            [
                'entity_id' => 'climate.salon',
                'state' => 'heat',
                'attributes' => [
                    'friendly_name' => 'Salon',
                    'current_temperature' => 20.4,
                    'temperature' => 21.0,
                    'hvac_mode' => 'heat',
                    'hvac_action' => 'heating',
                ],
                'last_updated' => '2026-12-02T10:00:00+00:00',
            ],
            ['entity_id' => 'sensor.exterior', 'state' => '5.2', 'attributes' => ['unit' => '°C']],
            [
                'entity_id' => 'climate.chambre',
                'state' => 'idle',
                'attributes' => [
                    'friendly_name' => 'Chambre',
                    'current_temperature' => 19.0,
                    'hvac_action' => 'idle',
                ],
            ],
            ['entity_id' => 'not-an-entity', 'state' => 'weird'],
        ]);

        $home = $keyValues->getValue(KeyValueKey::Home);
        self::assertIsArray($home);
        self::assertCount(4, $home['states']);
        self::assertArrayHasKey('updatedAt', $home);

        $heating = $keyValues->getValue(KeyValueKey::Heating);
        self::assertIsArray($heating);
        // Only climate entities are summarized, sorted by room name.
        self::assertSame(['Chambre', 'Salon'], array_column($heating['rooms'], 'name'));
        self::assertSame(['climate.chambre', 'climate.salon'], array_column($heating['rooms'], 'entityId'));
        self::assertSame(1, $heating['heatingRooms']);

        $salon = $heating['rooms'][1];
        self::assertSame(20.4, $salon['temperature']);
        self::assertSame(21.0, $salon['setpoint']);
        self::assertSame('heating', $salon['hvacAction']);
        self::assertTrue($salon['heating']);
        self::assertSame('2026-12-02T10:00:00+00:00', $salon['updatedAt']);

        $chambre = $heating['rooms'][0];
        self::assertSame(19.0, $chambre['temperature']);
        self::assertNull($chambre['setpoint']);
        self::assertFalse($chambre['heating']);
    }

    public function testRecordStatesWithoutClimateEntitiesStoresEmptySummary(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var HeatingService $service */
        $service = $container->get(HeatingService::class);
        /** @var KeyValueRepository $keyValues */
        $keyValues = $container->get(KeyValueRepository::class);

        $service->recordStates([
            ['entity_id' => 'sensor.exterior', 'state' => '5.2', 'attributes' => []],
        ]);

        $heating = $keyValues->getValue(KeyValueKey::Heating);
        self::assertIsArray($heating);
        self::assertSame([], $heating['rooms']);
        self::assertSame(0, $heating['heatingRooms']);
    }
}
