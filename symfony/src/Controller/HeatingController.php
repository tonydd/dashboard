<?php

namespace App\Controller;

use App\Service\HeatingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HeatingController extends AbstractController
{
    public function __construct(
        private readonly HeatingService $heatingService,
    ) {
    }

    #[Route('/heating', name: 'dashboard_heating', methods: ['GET'])]
    public function page(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('dashboard/heating.html.twig');
    }

    /**
     * History + statistics for the heating page charts; the range is clamped
     * to the retention window.
     */
    #[Route('/api/heating/history', name: 'api_heating_history', methods: ['GET'])]
    public function history(Request $request): JsonResponse
    {
        $days = $request->query->getInt('days', 7);

        return $this->json($this->heatingService->history($days));
    }
}
