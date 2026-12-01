<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\ServerMetricsMessage;
use App\Service\ServerMetricsService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ServerMetricsHandler
{
    public function __construct(private ServerMetricsService $serverMetrics)
    {
    }

    public function __invoke(ServerMetricsMessage $message): void
    {
        $this->serverMetrics->recordAndPrune();
    }
}
