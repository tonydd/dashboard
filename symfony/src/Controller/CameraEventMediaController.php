<?php

namespace App\Controller;

use App\Entity\CameraEvent;
use App\Message\TranscodeCameraClip;
use App\Repository\CameraEventRepository;
use App\Service\CameraEventRetention;
use App\Service\CameraMediaStorage;
use App\Service\MediaTooLargeException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Media of a camera event: the MP4 clip is uploaded by the node right after the
 * event is created, converted to WebM by the async worker, then read back by the
 * web pages (and the app) as files.
 */
class CameraEventMediaController extends AbstractController
{
    /** 60 s at the app default bitrate is ~7.5 MB; this cap leaves room. */
    private const MAX_CLIP_BYTES = 32 * 1024 * 1024;

    public function __construct(
        private readonly CameraEventRepository $events,
        private readonly CameraMediaStorage $storage,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
        private readonly CameraEventRetention $retention,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/camera/events/{id}/clip', name: 'api_camera_event_clip', methods: ['PUT'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_VIEWER')]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function uploadClip(int $id, Request $request): Response
    {
        $event = $this->events->find($id);
        if ($event === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $stream = $request->getContent(true);
        if (!is_resource($stream)) {
            return new Response('Un corps de requête est requis.', Response::HTTP_BAD_REQUEST);
        }

        // Garde-fou d'écriture : un volume à saturation refuserait le clip de
        // toute façon, on répond 507 avant d'avoir stocké quoi que ce soit.
        if ($this->storage->isNearlyFull()) {
            $this->logger->warning('Volume média caméra saturé, clip refusé', ['event' => $id]);

            return new Response('Espace de stockage média saturé.', Response::HTTP_INSUFFICIENT_STORAGE);
        }

        try {
            $stored = $this->storage->storeClip($event, $stream, self::MAX_CLIP_BYTES);
        } catch (MediaTooLargeException $exception) {
            return new Response($exception->getMessage(), Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        } catch (\RuntimeException) {
            return new Response('Enregistrement du clip impossible.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $absolute = $this->storage->absolutePath($stored['path']);
        $head = $absolute !== null ? (string) @file_get_contents($absolute, false, null, 0, 12) : '';
        if (substr($head, 4, 4) !== 'ftyp') {
            $this->storage->delete($stored['path']);

            return new Response('Le corps doit être un fichier MP4.', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $event->setClipPath($stored['path'])
            ->setClipBytes($stored['bytes'])
            ->setClipDurationMs($this->durationFromHeader($request));
        // Le worker lit la ligne en base : elle doit être écrite avant que le
        // message ne parte, sinon il ne voit ni le clip ni sa durée.
        $this->entityManager->flush();
        // Quota glissant : si la caméra dépasse son quota de vidéos sur 24 h, la
        // plus ancienne est libérée — y compris potentiellement celle-ci. Le 204
        // reste renvoyé, l'événement et son cliché subsistent.
        $this->enforceQuotaQuietly($event);
        // Conversion hors requête : le worker `async` produit le WebM et
        // supprime le MP4 une fois la copie compressée écrite.
        $this->messageBus->dispatch(new TranscodeCameraClip((int) $event->getId()));

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function enforceQuotaQuietly(CameraEvent $event): void
    {
        try {
            $this->retention->enforceDailyVideoQuota($event);
        } catch (\Throwable $exception) {
            $this->logger->warning('Quota vidéo par caméra non appliqué', ['exception' => $exception]);
        }
    }

    #[Route('/api/camera/events/{id}/snapshot.jpg', name: 'api_camera_event_snapshot', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_VIEWER')]
    public function snapshot(int $id): Response
    {
        return $this->media($this->findEvent($id)->getSnapshotPath(), 'image/jpeg');
    }

    #[Route('/api/camera/events/{id}/clip.mp4', name: 'api_camera_event_clip_file', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_VIEWER')]
    public function clip(int $id): Response
    {
        return $this->media($this->findEvent($id)->getClipPath(), 'video/mp4');
    }

    #[Route('/api/camera/events/{id}/clip.webm', name: 'api_camera_event_webm', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_VIEWER')]
    public function webm(int $id): Response
    {
        return $this->media($this->findEvent($id)->getWebmPath(), 'video/webm');
    }

    private function findEvent(int $id): \App\Entity\CameraEvent
    {
        return $this->events->find($id) ?? throw $this->createNotFoundException('Événement inconnu.');
    }

    private function media(?string $relative, string $contentType): Response
    {
        $absolute = $this->storage->absolutePath($relative);
        if ($absolute === null || !is_file($absolute)) {
            throw $this->createNotFoundException('Média absent.');
        }

        $response = new BinaryFileResponse($absolute);
        $response->headers->set('Content-Type', $contentType);
        // Private: the session cookie is the only key. BinaryFileResponse still
        // answers Range requests, which <video> seeking needs.
        $response->setPrivate();
        $response->setMaxAge(3600);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, basename($absolute));

        return $response;
    }

    private function durationFromHeader(Request $request): ?int
    {
        $raw = $request->headers->get('X-Clip-Duration-Ms');
        if ($raw === null || !ctype_digit($raw)) {
            return null;
        }
        $duration = (int) $raw;

        return $duration > 0 && $duration <= 10 * 60 * 1000 ? $duration : null;
    }
}
