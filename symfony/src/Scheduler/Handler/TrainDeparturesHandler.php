<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\TrainDeparturesMessage;
use App\Service\LocalTransportService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class TrainDeparturesHandler
{
    public function __construct(private LocalTransportService $transport)
    {
    }

    public function __invoke(TrainDeparturesMessage $message): void
    {
        $this->transport->update();
    }
}
