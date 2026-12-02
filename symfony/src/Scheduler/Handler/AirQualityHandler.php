<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\AirQualityMessage;
use App\Service\AirQualityService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class AirQualityHandler
{
    public function __construct(
        private readonly AirQualityService $airQualityService,
    ) {
    }

    public function __invoke(AirQualityMessage $message): void
    {
        $this->airQualityService->update();
    }
}
