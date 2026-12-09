<?php

namespace App\Controller;

use App\Entity\CameraEvent;
use App\Message\TranscodeCameraClip;
use App\Repository\CameraEventRepository;
use App\Service\CameraEventRetention;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Read-only admin screen over the motion incidents stored by the camera nodes.
 *
 * The list shows the snapshot taken when the motion was detected and the state of
 * the associated video; one click opens the event, where the WebM rendition plays
 * inline. The MP4 is kept on the device, so an event only carries one of the two
 * clips: the source while the worker converts it, the WebM afterwards.
 */
class CameraEventAdminController extends AbstractController
{
    private const EVENTS_PER_PAGE = 24;

    public function __construct(
        private readonly CameraEventRepository $events,
        private readonly MessageBusInterface $messageBus,
        private readonly CameraEventRetention $retention,
    ) {
    }

    #[Route('/ornithorynque/camera-events', name: 'admin_camera_events', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $camera = trim((string) $request->query->get('camera', ''));
        if (mb_strlen($camera) > 60) {
            $camera = mb_substr($camera, 0, 60);
        }
        $filter = $camera !== '' ? $camera : null;

        $total = $this->events->countEvents($filter);
        $pages = max(1, (int) ceil($total / self::EVENTS_PER_PAGE));
        $page = max(1, min($pages, (int) $request->query->get('page', '1')));

        return $this->render('dashboard/admin_camera_events.html.twig', [
            'events' => $this->events->findRecent($filter, self::EVENTS_PER_PAGE, ($page - 1) * self::EVENTS_PER_PAGE),
            'camera' => $camera,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'media' => $this->retention->mediaUsage(),
        ]);
    }

    #[Route('/ornithorynque/camera-events/{id}', name: 'admin_camera_event', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->render('dashboard/admin_camera_event.html.twig', [
            'event' => $this->findEvent($id),
            'message' => (string) $request->query->get('message', ''),
            'error' => (string) $request->query->get('error', ''),
        ]);
    }

    /**
     * Re-queues the conversion of a clip whose worker failed or ran too early
     * (before ffmpeg was available in the image, for instance).
     */
    #[Route('/ornithorynque/camera-events/{id}/retranscode', name: 'admin_camera_event_retranscode', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_camera_event', tokenKey: '_csrf_token')]
    public function retranscode(int $id): Response
    {
        $event = $this->findEvent($id);
        if ($event->getClipPath() === null) {
            return $this->redirectToEvent($event, 'error', 'Aucun clip source à convertir : la vidéo est absente ou déjà en WebM.');
        }

        $this->messageBus->dispatch(new TranscodeCameraClip((int) $event->getId()));

        return $this->redirectToEvent($event, 'message', 'Conversion relancée : le worker produit le WebM dans quelques instants.');
    }

    private function findEvent(int $id): CameraEvent
    {
        return $this->events->find($id) ?? throw $this->createNotFoundException('Événement inconnu.');
    }

    private function redirectToEvent(CameraEvent $event, string $flashType, string $message): Response
    {
        return $this->redirectToRoute('admin_camera_event', [
            'id' => $event->getId(),
            $flashType => $message,
        ]);
    }
}
