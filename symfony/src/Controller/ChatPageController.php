<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ChatPageController extends AbstractController
{
    #[Route('/chat', name: 'dashboard_chat', methods: ['GET'])]
    public function chat(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('chat/index.html.twig');
    }
}
