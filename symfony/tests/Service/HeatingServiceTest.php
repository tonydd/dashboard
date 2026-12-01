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

    public function testRecordStatesRecordsChangedRoomsInHistory(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var HeatingService $service */
        $service = $container->get(HeatingService::class);
        /** @var \App\Repository\HeatingStatRepository $history */
        $history = $container->get(\App\Repository\HeatingStatRepository::class);
        $this->clearHeatingHistory($container);

        $state = static fn (float $temperature, string $action): array => [
            'entity_id' => 'climate.salon',
            'state' => 'heat',
            'attributes' => [
                'friendly_name' => 'Salon',
                'current_temperature' => $temperature,
                'temperature' => 21.0,
                'hvac_mode' => 'heat',
                'hvac_action' => $action,
            ],
        ];

        $service->recordStates([$state(20.4, 'heating')]);
        $service->recordStates([$state(20.4, 'heating')]);
        $service->recordStates([$state(20.8, 'idle')]);

        $rows = $history->findAll();
        self::assertCount(2, $rows);
        self::assertSame(20.4, $rows[0]->getTemperature());
        self::assertTrue($rows[0]->isHeating());
        self::assertSame(20.8, $rows[1]->getTemperature());
        self::assertSame('idle', $rows[1]->getHvacAction());
    }

    public function testRecordStatesUsesWiserRoomNameAndActuatorEnergy(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var HeatingService $service */
        $service = $container->get(HeatingService::class);
        /** @var KeyValueRepository $keyValues */
        $keyValues = $container->get(KeyValueRepository::class);

        $service->recordStates([
            [
                // Wiser climates all share the same generic friendly_name; the
                // room name from the Wiser app lives in the "name" attribute.
                'entity_id' => 'climate.salon_wiser_room_chauffage',
                'state' => 'heat',
                'attributes' => [
                    'friendly_name' => 'Wiser Room Chauffage',
                    'name' => 'salon',
                    'current_temperature' => 20.0,
                    'hvac_action' => 'heating',
                ],
            ],
            [
                'entity_id' => 'climate.cuisine_wiser_room_chauffage',
                'state' => 'idle',
                'attributes' => [
                    'friendly_name' => 'Wiser Room Chauffage',
                    'name' => 'entrée',
                ],
            ],
            // Two actuators serve the salon; their counters are summed.
            ['entity_id' => 'sensor.salon_wiser_heatingactuator_energie_fournie', 'state' => '10.5', 'attributes' => []],
            ['entity_id' => 'sensor.salon_wiser_heatingactuator_energie_fournie_2', 'state' => '5.0', 'attributes' => []],
            ['entity_id' => 'sensor.salon_wiser_room_humidite', 'state' => '56', 'attributes' => ['unit_of_measurement' => '%']],
            ['entity_id' => 'sensor.wiser_heathub_04c883_signal', 'state' => 'VeryGood', 'attributes' => []],
        ]);

        $heating = $keyValues->getValue(KeyValueKey::Heating);
        self::assertIsArray($heating);
        self::assertSame(['Entrée', 'Salon'], array_column($heating['rooms'], 'name'));

        $salon = $heating['rooms'][1];
        self::assertSame(15.5, $salon['energyKwh']);
        self::assertSame(56.0, $salon['humidity']);
        self::assertNull($heating['rooms'][0]['energyKwh']);
        self::assertNull($heating['rooms'][0]['humidity']);

        // Each actuator counter is listed individually, named after its room.
        self::assertSame(
            [
                ['sensor.salon_wiser_heatingactuator_energie_fournie', 'Salon', 1, 10.5],
                ['sensor.salon_wiser_heatingactuator_energie_fournie_2', 'Salon', 2, 5.0],
            ],
            array_map(
                static fn (array $actuator): array => [$actuator['entityId'], $actuator['room'], $actuator['index'], $actuator['energyKwh']],
                $heating['actuators'],
            ),
        );
    }

    public function testHistoryAggregatesPerRoomStatistics(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        /** @var HeatingService $service */
        $service = $container->get(HeatingService::class);
        /** @var \Doctrine\ORM\EntityManagerInterface $entityManager */
        $entityManager = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
        /** @var \App\Repository\HeatingStatRepository $history */
        $history = $container->get(\App\Repository\HeatingStatRepository::class);
        $this->clearHeatingHistory($container);

        $now = new \DateTimeImmutable();
        $persist = static function (\App\Entity\HeatingStat $row) use ($entityManager): void {
            $entityManager->persist($row);
            $entityManager->flush();
        };

        $persist(
            (new \App\Entity\HeatingStat('climate.bureau', $now->modify('-40 minutes')))
                ->setTemperature(19.0)->setSetpoint(21.0)->setHvacMode('heat')->setHvacAction('heating')
                ->setEnergyKwh(100.0),
        );
        $persist(
            (new \App\Entity\HeatingStat('climate.bureau', $now->modify('-20 minutes')))
                ->setTemperature(20.0)->setSetpoint(21.0)->setHvacMode('heat')->setHvacAction('idle')
                ->setEnergyKwh(101.5),
        );
        $persist(
            (new \App\Entity\HeatingStat('climate.bureau', $now->modify('-5 minutes')))
                ->setTemperature(20.5)->setSetpoint(21.0)->setHvacMode('heat')->setHvacAction('heating')
                ->setEnergyKwh(101.5),
        );

        $result = $service->history(7);
        self::assertSame(7, $result['days']);
        self::assertCount(1, $result['rooms']);

        $room = $result['rooms'][0];
        self::assertSame('climate.bureau', $room['entityId']);
        self::assertSame(20.5, $room['summary']['currentTemp']);
        self::assertSame(19.0, $room['summary']['minTemp']);
        self::assertSame(20.5, $room['summary']['maxTemp']);
        self::assertSame(19.8, $room['summary']['avgTemp']);
        self::assertSame(66.7, $room['summary']['heatingPercent']);
        self::assertSame(101.5, $room['summary']['energyKwh']);
        self::assertSame(1.5, $room['summary']['consumedKwh']);
        self::assertCount(3, $room['points']);
        self::assertTrue($room['points'][0]['heating']);
        self::assertSame(100.0, $room['points'][0]['energyKwh']);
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

    private function clearHeatingHistory(\Symfony\Component\DependencyInjection\ContainerInterface $container): void
    {
        /** @var \Doctrine\ORM\EntityManagerInterface $entityManager */
        $entityManager = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
        /** @var \App\Repository\HeatingStatRepository $history */
        $history = $container->get(\App\Repository\HeatingStatRepository::class);

        foreach ($history->findAll() as $row) {
            $entityManager->remove($row);
        }
        $entityManager->flush();
    }
}
