<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\WeatherSnapshotMessage;
use App\Service\WeatherSnapshotService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class WeatherSnapshotHandler
{
    public function __construct(private Connection $connection, private WeatherSnapshotService $weather)
    {
    }

    public function __invoke(WeatherSnapshotMessage $message): void
    {
        if ($this->connection->fetchOne("SELECT 1 FROM notification_rule WHERE enabled = 1 AND source = 'outdoor' LIMIT 1") !== false) {
            $this->weather->update();
        }
    }
}
