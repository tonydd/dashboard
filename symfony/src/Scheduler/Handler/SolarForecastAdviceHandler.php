<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\SolarForecastAdviceMessage;
use App\Service\Solar\SolarForecastAdviceService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SolarForecastAdviceHandler
{
    public function __construct(private SolarForecastAdviceService $adviceService)
    {
    }

    public function __invoke(SolarForecastAdviceMessage $message): void
    {
        // Ne lève pas d'exception sur les dégradations attendues (météo, LLM) :
        // le transport async retenterait un appel LLM de plusieurs minutes.
        $this->adviceService->update();
    }
}