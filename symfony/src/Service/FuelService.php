<?php

namespace App\Service;

use App\Entity\FuelStat;
use App\Enum\FuelType;
use App\Repository\KeyValueRepository;
use App\Repository\FuelStatRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class FuelService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private KeyValueRepository $keyValueRepository,
        private SerializerInterface $serializer,
        private FuelStatRepository $fuelStatRepository
    ) {
    }

    public function update(): void
    {
        $url = 'https://api.prix-carburants.2aaz.fr/station/67250002';


        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        // Without timeouts a hung remote call would block the whole Messenger
        // worker and stall every scheduled job.
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/json',
        ]);

        $response = curl_exec($ch);

        $data = json_decode($response, true);

        $fuelData = $data['Fuels'];
        $fuels = [];
        foreach ($fuelData as $fuel) {
            if (in_array($fuel['shortName'], ['Gazole', 'SP95-E10', 'SP98'])) {

                $fuelStat = $this->fuelStatRepository->findLastByType(FuelType::from($fuel['picto']));
                if ($fuelStat && $fuelStat->getPrice() === $fuel['Price']['value']) {
                    $fuelStat->setTs(new \DateTimeImmutable());
                } else {
                    $fuelStat = new FuelStat();
                    $fuelStat->setPrice($fuel['Price']['value']);
                    $fuelStat->setTs(new \DateTimeImmutable());
                    $fuelStat->setType($fuel['picto']);
                    $this->entityManager->persist($fuelStat);
                }

                $fuels[FuelType::from($fuel['picto'])->name] = $fuelStat;
            }
        }
        $this->entityManager->flush();

        $this->keyValueRepository->setValue(
            FuelStat::currentValueKey(),
            $this->serializer->normalize($fuels),
        );
    }
}