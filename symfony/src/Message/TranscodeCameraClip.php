<?php

namespace App\Message;

/**
 * Asks the `async` worker to compress the clip of a camera event into WebM.
 *
 * Sent right after the node uploads its MP4, so the upload stays a short request.
 */
final readonly class TranscodeCameraClip
{
    public function __construct(public int $eventId)
    {
    }
}
