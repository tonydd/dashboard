<?php

namespace App\Command;

use App\Entity\DashboardUser;
use App\Repository\ChatUserProfileRepository;
use App\Repository\DashboardUserRepository;
use App\Service\Chat\ChatMemoryService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Importe le profil mémorisé d'un utilisateur depuis un fichier Markdown : le
 * contenu remplace la valeur stockée dans ChatUserProfile, sans passer par le
 * LLM. Le prochain summarize reconsolidera ce texte à partir de l'échange
 * suivant, en conservant ce qui reste vrai.
 *
 *   app:chat:profile:import ./profil-tablet.md --user=tablet
 */
#[AsCommand(
    name: 'app:chat:profile:import',
    description: 'Importe le profil mémorisé d\'un utilisateur depuis un fichier Markdown (remplace l\'existant).',
)]
final class ChatProfileImportCommand extends Command
{
    public function __construct(
        private readonly DashboardUserRepository $users,
        private readonly ChatUserProfileRepository $profiles,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Fichier Markdown contenant le profil')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant de l\'utilisateur cible (dashboard_user.username)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $username = $input->getOption('user');
        if (!is_string($username) || trim($username) === '') {
            $io->error('Option --user obligatoire : identifiant de l\'utilisateur cible.');

            return Command::INVALID;
        }
        $username = trim($username);

        $user = $this->users->findOneBy(['username' => $username]);
        if (!$user instanceof DashboardUser) {
            $io->error(sprintf('Utilisateur « %s » introuvable.', $username));

            return Command::INVALID;
        }

        $path = (string) $input->getArgument('file');
        if (!is_file($path) || !is_readable($path)) {
            $io->error(sprintf('Fichier illisible : %s', $path));

            return Command::INVALID;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            $io->error(sprintf('Lecture impossible : %s', $path));

            return Command::INVALID;
        }

        // Le profil est injecté tel quel dans le prompt : on se limite à
        // normaliser les fins de ligne et à retirer les blancs de bord.
        $profile = trim(str_replace(["\r\n", "\r"], "\n", $content));
        if ($profile === '') {
            $io->error(sprintf('Fichier vide : %s', $path));

            return Command::INVALID;
        }

        $previous = $this->profiles->findProfile($user)?->getProfile();
        $this->profiles->storeProfile($user, $profile);
        $this->em->flush();

        $io->success(sprintf(
            'Profil de « %s » remplacé : %d caractères%s.',
            $user->getUserIdentifier(),
            mb_strlen($profile),
            $previous === null || trim($previous) === '' ? ' (aucun profil précédent)' : sprintf(' (précédent : %d)', mb_strlen($previous)),
        ));
        if (mb_strlen($profile) > ChatMemoryService::PROFILE_MAX_CHARS) {
            $io->warning(sprintf(
                'Au-delà de %d caractères, le profil est tronqué à l\'injection dans le prompt (ChatMemoryService::PROFILE_MAX_CHARS).',
                ChatMemoryService::PROFILE_MAX_CHARS,
            ));
        }
        $io->writeln('Prise en compte au prochain prompt ; reconsolidé au prochain summarize (ou tout de suite avec app:chat:summarize --message-id=<id>).');

        return Command::SUCCESS;
    }
}
