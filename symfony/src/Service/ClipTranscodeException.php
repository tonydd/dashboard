<?php

namespace App\Service;

/**
 * Raised when ffmpeg cannot turn a clip into its WebM rendition.
 *
 * The message travels back through Messenger, which retries the message and
 * keeps the source file: a failed conversion never loses the clip.
 */
class ClipTranscodeException extends \RuntimeException
{
}
