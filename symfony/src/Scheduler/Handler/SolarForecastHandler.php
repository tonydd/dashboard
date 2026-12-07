<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\SolarForecastMessage;
use App\Service\SolarForecastService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SolarForecastHandler
{
    public function __construct(private SolarForecastService $forecastService)
    {
    }

    public function __invoke(SolarForecastMessage $message): void
    {
        $this->forecastService->update();
    }
}
