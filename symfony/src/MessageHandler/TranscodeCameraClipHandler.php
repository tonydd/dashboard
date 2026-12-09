<?php

namespace App\MessageHandler;

use App\Message\TranscodeCameraClip;
use App\Repository\CameraEventRepository;
use App\Service\CameraClipTranscoder;
use App\Service\CameraEventRetention;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class TranscodeCameraClipHandler
{
    public function __construct(
        private CameraEventRepository $events,
        private CameraClipTranscoder $transcoder,
        private CameraEventRetention $retention,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TranscodeCameraClip $message): void
    {
        // Retention may have dropped the event between upload and conversion.
        $event = $this->events->find($message->eventId);
        if ($event === null) {
            return;
        }

        $this->transcoder->transcode($event);

        try {
            // Le WebM vient d'être créé : l'événement peut être au-delà du quota
            // glissant (arrivé pendant la conversion) — la vidéo repart alors
            // avant l'application du budget d'espace.
            $this->retention->enforceDailyVideoQuota($event);
            $this->retention->enforceMediaBudget();
        } catch (\Throwable $exception) {
            // Une purge qui échoue ne doit jamais faire échouer la conversion :
            // le balayage horaire rattrape le dépassement.
            $this->logger->warning('Purge média après conversion impossible', ['exception' => $exception]);
        }
    }
}
