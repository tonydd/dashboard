<?php

namespace App\Controller;

use App\Repository\CameraEventRepository;
use App\Service\CameraTokenService;
use App\Service\TurnCredentialService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class CameraController extends AbstractController
{
    /** A page is a history view, not an export: 50 incidents is plenty. */
    private const EVENTS_PER_PAGE = 50;

    public function __construct(
        private readonly CameraTokenService $cameraTokens,
        private readonly TurnCredentialService $turnCredentials,
        private readonly CameraEventRepository $cameraEvents,
    ) {
    }

    #[Route('/camera', name: 'dashboard_camera', methods: ['GET'])]
    public function camera(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('dashboard/camera.html.twig');
    }

    #[Route('/camera/events', name: 'dashboard_camera_events', methods: ['GET'])]
    public function cameraEvents(Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }
        $camera = trim((string) $request->query->get('camera', ''));

        return $this->render('dashboard/camera_events.html.twig', [
            'events' => $this->cameraEvents->findRecent($camera !== '' ? $camera : null, self::EVENTS_PER_PAGE),
            'camera' => $camera,
        ]);
    }

    #[Route('/camera-node', name: 'dashboard_camera_node', methods: ['GET'])]
    public function cameraNode(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('dashboard/camera_node.html.twig');
    }

    #[Route('/api/camera/token', name: 'api_camera_token', methods: ['POST'])]
    #[IsGranted('ROLE_VIEWER')]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function token(Request $request): JsonResponse
    {
        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'A JSON object with a role value is required.'], Response::HTTP_BAD_REQUEST);
        }

        $role = is_array($payload) ? ($payload['role'] ?? null) : null;
        if ($role !== CameraTokenService::ROLE_PUBLISHER && $role !== CameraTokenService::ROLE_VIEWER) {
            return $this->json(['error' => "role must be 'publisher' or 'viewer'."], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $response = $this->cameraTokens->issue($role);
        // Additive field: web clients keep reading `token` only, native clients
        // get coturn credentials when the server has them configured.
        $iceServers = $this->turnCredentials->iceServers($role);
        if ($iceServers !== []) {
            $response['iceServers'] = $iceServers;
        }

        return $this->json($response);
    }
}
