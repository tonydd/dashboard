<?php

namespace App\Tests\Service;

use App\Entity\SolarStat;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Repository\SolarStatRepository;
use App\Service\SolarService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Serializer;
use Symfony\Contracts\Cache\CacheInterface;

final class SolarServiceTest extends TestCase
{
    /** KeyValue mocké avec capture des écritures setValue(). */
    private function keyValues(array &$written): KeyValueRepository
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('setValue')->willReturnCallback(
            static function (KeyValueKey $key, mixed $value) use (&$written): void {
                $written[] = [$key, $value];
            },
        );

        return $keyValues;
    }

    /** Serializer mocké : normalise un SolarStat en tableau lisible. */
    private function serializer(): Serializer
    {
        $serializer = $this->createMock(Serializer::class);
        $serializer->method('normalize')->willReturnCallback(
            static fn (SolarStat $stat): array => [
                'production' => $stat->getProduction(),
                'ts' => $stat->getTs()?->format(\DateTimeInterface::ATOM),
            ],
        );

        return $serializer;
    }

    private function service(
        EntityManagerInterface $entityManager,
        KeyValueRepository $keyValues,
        SolarStatRepository $solarStats,
    ): SolarService {
        return new SolarService(
            new NullLogger(),
            $entityManager,
            $this->createMock(CacheInterface::class),
            $keyValues,
            $this->serializer(),
            $solarStats,
            new Filesystem(),
        );
    }

    public function testRecordMeasurementPositiveValuePersistsStatAndRewritesCurrentKey(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())
            ->method('persist')
            ->with($this->callback(
                static fn (SolarStat $stat): bool => $stat->getProduction() === 452.5 && $stat->getTs() !== null,
            ));
        $entityManager->expects($this->once())->method('flush');

        $solarStats = $this->createMock(SolarStatRepository::class);
        $solarStats->method('findLast')->willReturn(null);

        $written = [];
        $service = $this->service($entityManager, $this->keyValues($written), $solarStats);

        $status = $service->recordMeasurement(452.5);

        $this->assertSame('recorded', $status);
        $this->assertCount(1, $written);
        [$key, $value] = $written[0];
        $this->assertSame(KeyValueKey::Solar, $key);
        $this->assertSame(452.5, $value['production']);
    }

    public function testRecordMeasurementSameValueAsLastAdvancesTsWithoutNewPersist(): void
    {
        $last = (new SolarStat())
            ->setProduction(452.5)
            ->setTs(new \DateTime('2026-12-20 10:00:00'));
        $previousTs = $last->getTs();

        $solarStats = $this->createMock(SolarStatRepository::class);
        $solarStats->method('findLast')->willReturn($last);

        // Deux mesures identiques de suite : aucune nouvelle ligne ne doit être insérée.
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->exactly(2))->method('flush');

        $written = [];
        $service = $this->service($entityManager, $this->keyValues($written), $solarStats);

        $this->assertSame('recorded', $service->recordMeasurement(452.5));
        $this->assertSame('recorded', $service->recordMeasurement(452.5));

        // Le ts de la dernière ligne a été avancé, pas de doublon inséré.
        $this->assertNotSame($previousTs->format(\DateTimeInterface::ATOM), $last->getTs()->format(\DateTimeInterface::ATOM));
        $this->assertCount(2, $written);
        [$key, $value] = $written[0];
        $this->assertSame(KeyValueKey::Solar, $key);
        $this->assertSame(452.5, $value['production']);
    }

    public function testRecordMeasurementZeroReturnsCurrentWithoutPersisting(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->never())->method('flush');

        $solarStats = $this->createMock(SolarStatRepository::class);
        $solarStats->expects($this->never())->method('findLast');

        $written = [];
        $service = $this->service($entityManager, $this->keyValues($written), $solarStats);

        $status = $service->recordMeasurement(0.0);

        $this->assertSame('current', $status);
        $this->assertCount(1, $written);
        [$key, $value] = $written[0];
        $this->assertSame(KeyValueKey::Solar, $key);
        $this->assertSame(0.0, $value['production']);
        $this->assertArrayHasKey('ts', $value);
    }

    public function testRecordMeasurementNegativeValueReturnsCurrent(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');

        $solarStats = $this->createMock(SolarStatRepository::class);
        $solarStats->expects($this->never())->method('findLast');

        $written = [];
        $service = $this->service($entityManager, $this->keyValues($written), $solarStats);

        $status = $service->recordMeasurement(-5.0);

        $this->assertSame('current', $status);
        $this->assertCount(1, $written);
        [, $value] = $written[0];
        $this->assertSame(-5.0, $value['production']);
    }

    public function testRecordCurrentProductionHonorsArgument(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $solarStats = $this->createMock(SolarStatRepository::class);

        $written = [];
        $service = $this->service($entityManager, $this->keyValues($written), $solarStats);

        $service->recordCurrentProduction(12.5);

        // L'argument est honoré (bug corrigé : pas de 0 en dur).
        $this->assertCount(1, $written);
        [$key, $value] = $written[0];
        $this->assertSame(KeyValueKey::Solar, $key);
        $this->assertSame(12.5, $value['production']);
        $this->assertArrayHasKey('ts', $value);
    }
}
