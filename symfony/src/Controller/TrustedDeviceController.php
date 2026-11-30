<?php

namespace App\Controller;

use App\Service\TrustedDeviceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class TrustedDeviceController extends AbstractController
{
    public function __construct(
        private readonly TrustedDeviceService $trustedDevices,
    ) {
    }

    #[Route('/trusted-devices', name: 'trusted_devices', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $rawToken = (string) $request->cookies->get(TrustedDeviceService::COOKIE_NAME, '');
        $currentDevice = $rawToken !== '' ? $this->trustedDevices->findByToken($rawToken) : null;

        return $this->render('dashboard/trusted_devices.html.twig', [
            'devices' => $this->trustedDevices->list(),
            'currentDeviceId' => $currentDevice['id'] ?? null,
        ]);
    }

    #[Route('/trusted-devices', name: 'trusted_devices_action', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('trusted_devices', tokenKey: '_csrf_token')]
    public function action(Request $request): Response
    {
        $action = (string) $request->request->get('action', '');
        $response = $this->redirectToRoute('trusted_devices');

        if ($action === 'trust') {
            $user = $this->getUser();
            if ($user !== null) {
                $name = (string) $request->request->get('name', '');
                $registered = $this->trustedDevices->register(
                    $user->getUserIdentifier(),
                    $name,
                    $request->headers->get('User-Agent'),
                );
                $response->headers->setCookie($this->trustedDevices->createCookie($registered['token']));
            }

            return $response;
        }

        if ($action === 'revoke') {
            $id = (string) $request->request->get('id', '');
            $rawToken = (string) $request->cookies->get(TrustedDeviceService::COOKIE_NAME, '');
            $currentDevice = $rawToken !== '' ? $this->trustedDevices->findByToken($rawToken) : null;

            if ($id !== '') {
                $this->trustedDevices->revoke($id);
                if ($currentDevice !== null && $currentDevice['id'] === $id) {
                    $response->headers->setCookie($this->trustedDevices->createClearCookie());
                }
            }

            return $response;
        }

        return $response;
    }
}
