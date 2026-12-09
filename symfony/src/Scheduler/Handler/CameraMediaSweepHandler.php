<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\CameraMediaSweepMessage;
use App\Service\CameraMediaMaintenance;
use App\Service\CameraEventRetention;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Filet de sécurité du volume média caméra : le contrôleur et le worker ne
 * purgent jamais pendant une conversion en cours, ce balayage horaire rattrape
 * les orphelins, les tailles manquantes et les dépassements du budget.
 */
#[AsMessageHandler]
final readonly class CameraMediaSweepHandler
{
    public function __construct(
        private CameraMediaMaintenance $maintenance,
        private CameraEventRetention $retention,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(CameraMediaSweepMessage $message): void
    {
        try {
            $report = $this->maintenance->sweep();
            $this->logger->info('Balayage média caméra terminé', [
                'orphans' => \count($report['orphans']),
                'backfilled' => $report['backfilled'],
            ]);
            $this->retention->enforceMediaBudget();
        } catch (\Throwable $exception) {
            $this->logger->warning('Balayage média caméra impossible', ['exception' => $exception]);
        }
    }
}
