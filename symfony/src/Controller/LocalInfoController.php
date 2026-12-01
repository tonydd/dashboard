<?php

namespace App\Controller;

use App\Service\LocalTransportService;
use App\Service\WasteCollectionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class LocalInfoController extends AbstractController
{
    #[Route('/api/local/trains', name: 'api_local_trains', methods: ['GET'])]
    public function trains(LocalTransportService $transport): JsonResponse
    {
        return $this->json($transport->departures());
    }

    #[Route('/api/local/waste', name: 'api_local_waste', methods: ['GET'])]
    public function waste(WasteCollectionService $waste): JsonResponse
    {
        return $this->json($waste->nextCollections());
    }
}
