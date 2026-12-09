<?php

namespace App\MessageHandler;

use App\Message\TranscodeCameraClip;
use App\Repository\CameraEventRepository;
use App\Service\CameraClipTranscoder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class TranscodeCameraClipHandler
{
    public function __construct(
        private CameraEventRepository $events,
        private CameraClipTranscoder $transcoder,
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
    }
}
