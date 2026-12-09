<?php

namespace App\Service;

/** Raised when an upload exceeds the media size cap. */
class MediaTooLargeException extends \RuntimeException
{
}
