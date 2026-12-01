<?php

namespace App\Controller;

use App\Entity\PushDevice;
use App\Repository\PushDeviceRepository;
use App\Service\PushDeviceService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class PushDeviceController extends AbstractController
{
    public function __construct(
        private readonly PushDeviceService $pushDevices,
        private readonly PushDeviceRepository $devices,
        private readonly string $vapidPublicKey,
        private readonly string $vapidPrivateKey,
        private readonly string $vapidSubject,
        private readonly string $appTimezone,
    ) {
    }

    #[Route('/notifications', name: 'notifications', methods: ['GET'])]
    public function page(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('dashboard/notifications.html.twig', [
            'vapidPublicKey' => $this->isConfigured() ? $this->vapidPublicKey : '',
            'devices' => $this->isGranted('ROLE_ADMIN') ? $this->devices->findBy([], ['name' => 'ASC']) : [],
            'appTimezone' => $this->appTimezone,
        ]);
    }

    #[Route('/notification-detail', name: 'notification_detail', methods: ['GET'])]
    public function detail(): Response
    {
        $response = $this->render('dashboard/notification_detail.html.twig');
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    #[Route('/api/push/device', name: 'api_push_device', methods: ['GET'])]
    public function current(Request $request): JsonResponse
    {
        $device = $this->currentDevice($request);

        $response = $this->json($device === null ? ['device' => null] : ['device' => $this->deviceData($device)]);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    #[Route('/api/push/device', name: 'api_push_device_register', methods: ['POST'])]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function register(Request $request): JsonResponse
    {
        if (strlen($request->getContent()) > 8192) {
            return $this->json(['error' => 'Abonnement trop volumineux.'], 413);
        }
        try {
            $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'JSON invalide.'], 400);
        }
        $installation = $request->headers->get('X-Push-Installation', '');
        $credential = $request->headers->get('X-Push-Credential', '');
        if (!preg_match('/\A[a-f0-9]{64}\z/', $installation) || !preg_match('/\A[a-f0-9]{64}\z/', $credential)
            || !is_array($data) || !PushDeviceService::validName($data['name'] ?? null)
            || !PushDeviceService::validSubscription($data['subscription'] ?? null)) {
            return $this->json(['error' => 'Identité, nom ou abonnement invalide.'], 422);
        }
        if (!$this->isConfigured()) {
            return $this->json(['error' => 'Notifications non configurées sur le serveur.'], 503);
        }
        if (($data['activate'] ?? false) !== true) {
            $current = $this->currentDevice($request);
            if ($current === null || !$current->isActive()) {
                return $this->json(['error' => 'Activez explicitement cet appareil.'], 403);
            }
        }
        try {
            $device = $this->pushDevices->register($installation, $credential, trim($data['name']), $data['subscription'], ($data['activate'] ?? false) === true);
        } catch (\DomainException) {
            return $this->json(['error' => 'Identité de cet appareil invalide.'], 403);
        } catch (UniqueConstraintViolationException) {
            return $this->json(['error' => 'Cet abonnement appartient déjà à un autre appareil. Désabonnez ce navigateur avant de réessayer.'], 409);
        }

        return $this->json(['device' => $this->deviceData($device)]);
    }

    #[Route('/api/push/device', name: 'api_push_device_remove', methods: ['DELETE'])]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function remove(Request $request): JsonResponse
    {
        $device = $this->currentDevice($request);
        if ($device === null) {
            return $this->json(['error' => 'Appareil introuvable.'], 404);
        }
        $this->pushDevices->revoke($device);

        return $this->json(['device' => $this->deviceData($device)]);
    }

    #[Route('/api/push/devices/{id}', name: 'api_push_device_admin', requirements: ['id' => '\d+'], methods: ['PATCH', 'DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function manage(int $id, Request $request): JsonResponse
    {
        $device = $this->devices->find($id);
        if ($device === null) {
            return $this->json(['error' => 'Appareil introuvable.'], 404);
        }
        if ($request->isMethod('DELETE')) {
            $this->pushDevices->revoke($device);
        } else {
            try {
                $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $this->json(['error' => 'JSON invalide.'], 400);
            }
            if (!is_array($data) || !PushDeviceService::validName($data['name'] ?? null)) {
                return $this->json(['error' => 'Nom invalide.'], 422);
            }
            $this->pushDevices->rename($device, trim($data['name']));
        }

        return $this->json(['device' => $this->deviceData($device)]);
    }

    private function currentDevice(Request $request): ?PushDevice
    {
        return $this->pushDevices->authenticate(
            $request->headers->get('X-Push-Installation', ''),
            $request->headers->get('X-Push-Credential', ''),
        );
    }

    private function deviceData(PushDevice $device): array
    {
        return ['id' => $device->getId(), 'name' => $device->getName(), 'active' => $device->isActive()];
    }

    private function isConfigured(): bool
    {
        return $this->vapidPublicKey !== '' && $this->vapidPrivateKey !== '' && $this->vapidSubject !== '';
    }
}
