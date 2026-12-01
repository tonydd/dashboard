<?php

namespace App\Command;

use App\Service\LocalTransportService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:trains:refresh', description: 'Refresh Soultz-sous-Forêts train departures')]
final readonly class RefreshTrainDeparturesCommand
{
    public function __construct(private LocalTransportService $transport)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $this->transport->update();
        $output->writeln('Train departures refreshed.');

        return Command::SUCCESS;
    }
}
