<?php

namespace App\Controller;

use App\Entity\DashboardUser;
use App\Service\Chat\ChatDefaultModeService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ChatPageController extends AbstractController
{
    public function __construct(
        private readonly ChatDefaultModeService $defaultModes,
    ) {
    }

    #[Route('/chat', name: 'dashboard_chat', methods: ['GET'])]
    public function chat(): Response
    {
        $user = $this->getUser();
        if (!$user) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('chat/index.html.twig', [
            'defaultMode' => $this->defaultModes->configuredFor($user instanceof DashboardUser ? $user : null),
        ]);
    }
}
