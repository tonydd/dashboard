<?php

namespace App\Tests\Repository;

use App\Entity\KeyValue;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class KeyValueRepositoryTest extends TestCase
{
    public function testReturnsNullWhenKeyDoesNotExist(): void
    {
        $repository = $this->repositoryMock();
        $repository->expects($this->once())
            ->method('findStoredEntry')
            ->with(KeyValueKey::Fuel)
            ->willReturn(null);

        self::assertNull($repository->getValue(KeyValueKey::Fuel));
    }

    public function testReturnsStoredValueForKey(): void
    {
        $stored = (new KeyValue())
            ->setKey(KeyValueKey::Fuel)
            ->setValue(['fuel' => ['price' => 1.5]]);
        $repository = $this->repositoryMock();
        $repository->expects($this->once())
            ->method('findStoredEntry')
            ->with(KeyValueKey::Fuel)
            ->willReturn($stored);

        self::assertSame(['fuel' => ['price' => 1.5]], $repository->getValue(KeyValueKey::Fuel));
    }

    public function testSecondReadIsServedFromCacheWithoutQueryingDatabase(): void
    {
        $stored = (new KeyValue())
            ->setKey(KeyValueKey::Fuel)
            ->setValue('cached');

        $repository = $this->repositoryMock();
        $repository->expects($this->once())
            ->method('findStoredEntry')
            ->with(KeyValueKey::Fuel)
            ->willReturn($stored);

        self::assertSame('cached', $repository->getValue(KeyValueKey::Fuel));
        self::assertSame('cached', $repository->getValue(KeyValueKey::Fuel));
        self::assertSame($stored->getUpdatedAt(), $repository->getUpdatedAt(KeyValueKey::Fuel));
        self::assertSame(['value' => 'cached', 'updatedAt' => $stored->getUpdatedAt()], $repository->getSnapshot(KeyValueKey::Fuel));
    }

    public function testSetValueInvalidatesTheCache(): void
    {
        $first = (new KeyValue())
            ->setKey(KeyValueKey::Fuel)
            ->setValue('old');
        $second = (new KeyValue())
            ->setKey(KeyValueKey::Fuel)
            ->setValue('new');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('flush');

        $repository = $this->repositoryMock($entityManager);
        $repository->method('findOneBy')->willReturn($first);

        $storedByKeyRead = [$first, $second];
        $reads = 0;
        $repository->expects($this->exactly(2))
            ->method('findStoredEntry')
            ->willReturnCallback(static function () use (&$reads, $storedByKeyRead): KeyValue {
                return $storedByKeyRead[$reads++];
            });

        self::assertSame('old', $repository->getValue(KeyValueKey::Fuel));

        $repository->setValue(KeyValueKey::Fuel, 'new');

        self::assertSame('new', $repository->getValue(KeyValueKey::Fuel));
    }

    public function testCreatesAndPersistsValueWhenKeyIsNew(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())
            ->method('persist')
            ->with($this->callback(static fn (KeyValue $value): bool =>
                $value->getKey() === KeyValueKey::Background
                && $value->getValue() === 'background.jpg'
            ));
        $entityManager->expects($this->once())->method('flush');

        $repository = $this->repositoryMock($entityManager);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['key' => KeyValueKey::Background])
            ->willReturn(null);

        $repository->setValue(KeyValueKey::Background, 'background.jpg');
    }

    public function testUpdatesExistingValueWithoutCreatingAnotherRow(): void
    {
        $stored = (new KeyValue())
            ->setKey(KeyValueKey::ThermorScheduleState)
            ->setValue(['isOffPeak' => false]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->once())->method('flush');

        $repository = $this->repositoryMock($entityManager);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['key' => KeyValueKey::ThermorScheduleState])
            ->willReturn($stored);

        $repository->setValue(KeyValueKey::ThermorScheduleState, ['isOffPeak' => true]);

        self::assertSame(['isOffPeak' => true], $stored->getValue());
    }

    private function repositoryMock(?EntityManagerInterface $entityManager = null): KeyValueRepository
    {
        $repository = $this->getMockBuilder(KeyValueRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOneBy', 'getEntityManager', 'findStoredEntry'])
            ->getMock();

        if ($entityManager !== null) {
            $repository->method('getEntityManager')->willReturn($entityManager);
        }

        $cache = new ArrayAdapter();
        $cacheProperty = new \ReflectionProperty(KeyValueRepository::class, 'cache');
        $cacheProperty->setValue($repository, $cache);

        return $repository;
    }
}
