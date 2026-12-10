<?php

namespace App\Command;

use App\Exception\DistillTeacherException;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\OpenRouterTeacher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Test canari du modèle enseignant, sur une requête synthétique uniquement.
 *
 *   app:distill:canary --live
 *
 * Aucune conversation n'est lue ni transmise : le contenu est un jeu de test
 * figé, sans donnée personnelle. Sert à vérifier, avant d'activer le timer,
 * que le modèle épinglé répond bien, qu'il est gratuit et distillable, et que
 * la politique de confidentialité demandée est acceptée par un fournisseur.
 */
#[AsCommand(
    name: 'app:distill:canary',
    description: 'Vérifie le modèle enseignant OpenRouter avec une requête synthétique (un seul appel).',
)]
final class DistillCanaryCommand extends Command
{
    private const FIXTURE_MESSAGES = [
        ['role' => 'system', 'content' => 'Tu réponds en français, de façon concise et factuelle.'],
        ['role' => 'user', 'content' => "QUESTION :\nQuelle est la différence entre la mémoire résidente (RSS) et la mémoire verrouillée d'un processus ?\n\nSOURCES ET EXTRAITS :\n[1] Documentation procfs — https://man7.org/linux/man-pages/man5/proc.5.html\nRSS désigne les pages actuellement en mémoire physique ; les pages verrouillées ne peuvent pas être échangées.\n\nCite les sources utiles entre crochets."],
    ];

    public function __construct(
        private readonly OpenRouterTeacher $teacher,
        private readonly DistillSettings $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('live', null, InputOption::VALUE_NONE, 'Effectue réellement l\'appel externe (sinon rien n\'est envoyé)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($errors = $this->settings->openRouterConfigurationErrors()) {
            $io->error('Configuration OpenRouter incomplète : '.implode(', ', $errors));

            return Command::FAILURE;
        }
        $policy = $this->settings->providerPolicy();
        $io->table(['Paramètre', 'Valeur'], [
            ['Modèle épinglé', $this->settings->openRouterModel()],
            ['Politique', sprintf(
                'data_collection=%s, zdr=%s, enforce_distillable_text=%s',
                $policy['data_collection'],
                $policy['zdr'] ? 'true' : 'false',
                $policy['enforce_distillable_text'] ? 'true' : 'false',
            )],
            ['Budget de sortie', (string) $this->settings->openRouterMaxOutputTokens().' jetons'],
        ]);

        if (!$input->getOption('live')) {
            $io->warning('Aucun appel effectué. Relancer avec --live pour le canari.');

            return Command::SUCCESS;
        }

        try {
            $quota = $this->teacher->fetchQuota();
            $io->table(['Quota gratuit (jour UTC)', 'Valeur'], [
                ['Utilisé', (string) ($quota->used ?? 'inconnu')],
                ['Plafond', (string) ($quota->limit ?? 'inconnu')],
                ['Restant', (string) ($quota->remaining ?? 'inconnu')],
            ]);
            if (!$quota->allowsAnotherRequest()) {
                $io->error('Quota gratuit épuisé pour aujourd\'hui : aucun appel effectué.');

                return Command::FAILURE;
            }

            $result = $this->teacher->complete(self::FIXTURE_MESSAGES);
        } catch (DistillTeacherException $e) {
            $io->error('Canari en échec : '.$e->reason.($e->retryAfterSeconds !== null ? ' (Retry-After '.$e->retryAfterSeconds.' s)' : ''));

            return Command::FAILURE;
        }

        $io->table(['Résultat', 'Valeur'], [
            ['Modèle demandé', $result->requestedModel],
            ['Modèle servi', (string) ($result->actualModel ?? 'inconnu')],
            ['Fournisseur', (string) ($result->provider ?? 'inconnu')],
            ['Latence', $result->latencyMs.' ms'],
            ['Jetons', sprintf('%s → %s', $result->promptTokens ?? '?', $result->completionTokens ?? '?')],
            ['Longueur de réponse', mb_strlen($result->content).' caractères'],
        ]);
        $io->success('Canari réussi : politique de confidentialité acceptée et réponse non vide reçue.');
        $io->note('Vérifier le modèle servi : s\'il diffère du modèle épinglé, ne pas activer le timer.');

        return Command::SUCCESS;
    }
}
