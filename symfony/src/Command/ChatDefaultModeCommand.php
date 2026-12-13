<?php

namespace App\Command;

use App\Entity\DashboardUser;
use App\Repository\DashboardUserRepository;
use App\Service\Chat\ChatDefaultModeService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Règle (ou affiche) le mode Minichat par défaut d'un utilisateur : c'est le
 * mode présélectionné à chaque ouverture de /chat, prioritaire sur le dernier
 * mode mémorisé par le navigateur. Même réglage que la section « Mode Minichat
 * par défaut » de l'admin /ornithorynque/chat-ia.
 *
 *   php bin/console app:chat:mode tablet                    # affiche le défaut courant
 *   php bin/console app:chat:mode tablet local               # Local par défaut
 *   php bin/console app:chat:mode tablet default             # revient au défaut du code
 */
#[AsCommand(
    name: 'app:chat:mode',
    description: 'Affiche ou règle le mode Minichat par défaut d\'un utilisateur (Local, Assistant, Pro).',
)]
final class ChatDefaultModeCommand extends Command
{
    /** Valeurs de l'argument qui suppriment le défaut configuré. */
    private const CLEAR_KEYWORDS = ['default', 'none', '-'];

    public function __construct(
        private readonly DashboardUserRepository $users,
        private readonly ChatDefaultModeService $defaultModes,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('user', InputArgument::REQUIRED, 'Identifiant de l\'utilisateur (dashboard_user.username)')
            ->addArgument('mode', InputArgument::OPTIONAL, sprintf(
                'Mode par défaut : %s ; « default » pour revenir au défaut du code',
                implode(', ', ChatDefaultModeService::SELECTIONS),
            ));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $username = trim((string) $input->getArgument('user'));
        if ($username === '') {
            $io->error('Argument user obligatoire : identifiant de l\'utilisateur cible.');

            return Command::INVALID;
        }

        $user = $this->users->findOneBy(['username' => $username]);
        if (!$user instanceof DashboardUser) {
            $io->error(sprintf('Utilisateur « %s » introuvable.', $username));

            return Command::INVALID;
        }

        $mode = $input->getArgument('mode');
        if ($mode === null) {
            $configured = $this->defaultModes->configuredFor($user);
            $io->writeln(sprintf(
                'Mode Minichat par défaut de « %s » : %s',
                $user->getUserIdentifier(),
                $configured === null
                    ? sprintf('%s (défaut du code)', ChatDefaultModeService::label(ChatDefaultModeService::DEFAULT_SELECTION))
                    : sprintf('%s (%s)', ChatDefaultModeService::label($configured), $configured),
            ));

            return Command::SUCCESS;
        }

        $mode = trim((string) $mode);
        if (in_array($mode, self::CLEAR_KEYWORDS, true)) {
            $this->defaultModes->save($user, null);
            $io->success(sprintf(
                'Mode Minichat par défaut de « %s » supprimé : %s à l\'ouverture, et le dernier mode choisi dans le navigateur reprend la main.',
                $user->getUserIdentifier(),
                ChatDefaultModeService::label(ChatDefaultModeService::DEFAULT_SELECTION),
            ));

            return Command::SUCCESS;
        }

        // Valeurs historiques (ex. « local:deep ») acceptées et normalisées
        // vers la sélection fusionnée « local ».
        $mode = ChatDefaultModeService::LEGACY_TO_SELECTION[$mode] ?? $mode;
        if (!in_array($mode, ChatDefaultModeService::SELECTIONS, true)) {
            $io->error(sprintf(
                'Mode « %s » inconnu. Valeurs acceptées : %s ; « default » pour supprimer le défaut.',
                $mode,
                implode(', ', ChatDefaultModeService::SELECTIONS),
            ));

            return Command::INVALID;
        }

        $this->defaultModes->save($user, $mode);
        $io->success(sprintf(
            'Mode Minichat par défaut de « %s » : %s (%s). Effet au prochain chargement du chat.',
            $user->getUserIdentifier(),
            ChatDefaultModeService::label($mode),
            $mode,
        ));

        return Command::SUCCESS;
    }
}
