<?php

namespace App\Repository;

use App\Entity\KeyValue;
use App\Enum\KeyValueKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @extends ServiceEntityRepository<KeyValue>
 */
class KeyValueRepository extends ServiceEntityRepository
{
    private const CACHE_PREFIX = 'key_value.';

    public function __construct(ManagerRegistry $registry, private CacheInterface $cache)
    {
        parent::__construct($registry, KeyValue::class);
    }

    public function getValue(KeyValueKey $key): mixed
    {
        return $this->getCachedEntry($key)['value'];
    }

    public function getUpdatedAt(KeyValueKey $key): ?\DateTimeInterface
    {
        return $this->getCachedEntry($key)['updatedAt'];
    }

    /** @return array{value: mixed, updatedAt: ?\DateTimeInterface} */
    public function getSnapshot(KeyValueKey $key): array
    {
        return $this->getCachedEntry($key);
    }

    /**
     * Values are cached in Valkey without expiry; setValue() invalidates the
     * entry on every write, so a cached value is always the last written one.
     */
    private function getCachedEntry(KeyValueKey $key): array
    {
        return $this->cache->get(self::CACHE_PREFIX.$key->name, function (ItemInterface $item) use ($key): array {
            $item->expiresAfter(null);

            $storedKeyValue = $this->findStoredEntry($key);

            return [
                'value' => $storedKeyValue?->getValue(),
                'updatedAt' => $storedKeyValue?->getUpdatedAt(),
            ];
        });
    }

    /**
     * HINT_REFRESH bypasses the identity map: a long-lived worker holding a
     * stale entity must not repopulate the cache with it.
     */
    protected function findStoredEntry(KeyValueKey $key): ?KeyValue
    {
        return $this->createQueryBuilder('k')
            ->where('k.key = :key')
            ->setParameter('key', $key)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function setValue(KeyValueKey $key, mixed $value): void
    {
        try {
            $this->doSetValue($key, $value);
        } catch (UniqueConstraintViolationException) {
            // Two workers can insert the same key concurrently: drop the lost
            // insert and update the winning row instead.
            $this->getEntityManager()->clear(KeyValue::class);
            $this->doSetValue($key, $value);
        } finally {
            $this->cache->delete(self::CACHE_PREFIX.$key->name);
        }
    }

    public function removeByKey(KeyValueKey $key): void
    {
        $entityManager = $this->getEntityManager();
        foreach ($this->findBy(['key' => $key]) as $keyValue) {
            $entityManager->remove($keyValue);
        }
        $entityManager->flush();

        $this->cache->delete(self::CACHE_PREFIX.$key->name);
    }

    private function doSetValue(KeyValueKey $key, mixed $value): void
    {
        $storedKeyValue = $this->findOneBy(['key' => $key]);
        $entityManager = $this->getEntityManager();
        $isNew = $storedKeyValue === null;
        $keyValue = $storedKeyValue ?? (new KeyValue())->setKey($key);

        $keyValue->setValue($value);
        $keyValue->setUpdatedAt(new \DateTimeImmutable());
        if ($isNew) {
            $entityManager->persist($keyValue);
        }

        $entityManager->flush();
    }
}
