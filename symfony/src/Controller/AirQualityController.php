<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/airQuality')]
class AirQualityController extends AbstractController
{
    public function __invoke(KeyValueRepository $keyValueRepository): JsonResponse
    {
        $airQuality = $keyValueRepository->getValue(KeyValueKey::AirQuality) ?? [];
        return $this->json($airQuality);
    }
}
