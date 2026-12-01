<?php

namespace App\Repository;

use App\Entity\KeyValue;
use App\Enum\KeyValueKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KeyValue>
 */
class KeyValueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KeyValue::class);
    }

    public function getValue(KeyValueKey $key): mixed
    {
        return $this->findOneBy(['key' => $key])?->getValue();
    }

    public function getUpdatedAt(KeyValueKey $key): ?\DateTimeInterface
    {
        return $this->findOneBy(['key' => $key])?->getUpdatedAt();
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
        }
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
