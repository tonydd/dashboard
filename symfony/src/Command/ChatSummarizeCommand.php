<?php

namespace App\Command;

use App\Entity\ChatMessage;
use App\Message\SummarizeChatMessage;
use App\Repository\ChatMessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Force la génération immédiate des résumés (mémoire chat) sans attendre
 * le délai d'1 min du sweep — utile pour les tests et le débogage.
 *
 *   app:chat:summarize                   # messages done sans résumé, sous le plafond de tentatives
 *   app:chat:summarize --message-id=42   # un message précis (réarme son compteur de tentatives)
 *   app:chat:summarize --reset-attempts  # réarme les messages abandonnés par le sweep, puis les dispatche
 */
#[AsCommand(
    name: 'app:chat:summarize',
    description: 'Dispatche immédiatement la génération des résumés de la mémoire chat (sans attendre le sweep à +1 min).',
)]
final class ChatSummarizeCommand extends Command
{
    private const MAX_DISPATCH = 50;

    public function __construct(
        private readonly ChatMessageRepository $messages,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('message-id', null, InputOption::VALUE_REQUIRED, 'ID d\'un message précis à résumer (remet son compteur de tentatives à zéro)')
            ->addOption('reset-attempts', null, InputOption::VALUE_NONE, 'Réarme les messages abandonnés par le sweep (compteur au plafond) avant de les dispatcher');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $messageId = $input->getOption('message-id');
        if ($messageId !== null) {
            $message = $this->messages->find((int) $messageId);
            if (!$message instanceof ChatMessage) {
                $io->error("Message {$messageId} introuvable.");

                return Command::INVALID;
            }
            // Un message au plafond n'est plus repris par le sweep : ce dispatch
            // explicite est la façon de réessayer après correction de la cause.
            $message->setSummaryAttempts(0);
            $this->em->flush();
            $this->bus->dispatch(new SummarizeChatMessage($message->getId()));
            $io->success("SummarizeChatMessage dispatché pour le message {$message->getId()}.");

            return Command::SUCCESS;
        }

        $reset = (bool) $input->getOption('reset-attempts');
        if ($reset) {
            $resetCount = $this->messages->resetExhaustedSummaryAttempts();
            $io->note(sprintf('%d message(s) abandonné(s) réarmé(s).', $resetCount));
        }

        // Sans option : tous les messages assistant done sans résumé, quelle que
        // soit la date de la réponse (le sweep, lui, n'agit qu'après 1 min).
        $targets = $this->messages->findUnsummarizedDone(0, self::MAX_DISPATCH);
        foreach ($targets as $message) {
            $this->bus->dispatch(new SummarizeChatMessage((int) $message->getId()));
        }
        $io->success(sprintf('%d SummarizeChatMessage dispatché(s).', count($targets)));

        return Command::SUCCESS;
    }
}
