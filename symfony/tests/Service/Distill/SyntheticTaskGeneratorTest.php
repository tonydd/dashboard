<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\DistillRecordValidator;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\SyntheticTaskGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Tâches synthétiques du mode « fill » : détermination complète, aucun appel
 * réseau, aucun contenu utilisateur, messages conformes au contrat d'export.
 */
final class SyntheticTaskGeneratorTest extends TestCase
{
    private const EXPECTED_TOPICS = [
        'recherche_web',
        'croisement_sources',
        'redaction_fr',
        'classification',
        'resume',
        'entites',
        'sortie_structuree',
        'calculs_dates_unites',
        'refus_incertitude',
        'suivi_consigne',
        'decision_recherche',
        'selection_sources',
    ];

    public function testTasksAreDeterministicAcrossCalls(): void
    {
        $generator = new SyntheticTaskGenerator();

        self::assertSame($generator->tasks(10), $generator->tasks(10), 'Deux générations successives sont identiques octet pour octet.');
        self::assertSame($generator->task(3), $generator->task(3));
        self::assertNotSame($generator->task(3), $generator->task(4), 'Deux tâches distinctes diffèrent.');
    }

    public function testTopicsRotateOverTheExpectedVocabulary(): void
    {
        $generator = new SyntheticTaskGenerator();

        $topics = array_map(static fn (array $task): string => $task['topic'], $generator->tasks(12));

        self::assertCount(12, array_values(array_unique($topics)), 'Les 12 sujets attendus sont couverts par la rotation.');
        foreach ($topics as $topic) {
            self::assertContains($topic, self::EXPECTED_TOPICS);
        }
        // Rotation : la 13e tâche (index 12 % 12 = 0) retombe sur le sujet de la 1re.
        self::assertSame($topics[0], $generator->task(12)['topic']);
    }

    public function testMessagesAreExportContractCompliantAndContainNoUserData(): void
    {
        $validator = new DistillRecordValidator();
        $generator = new SyntheticTaskGenerator();

        foreach ($generator->tasks(24) as $task) {
            self::assertIsString($task['topic']);
            self::assertIsInt($task['seed']);
            $messages = $task['messages'];
            self::assertGreaterThanOrEqual(2, count($messages));
            $last = $messages[array_key_last($messages)];
            self::assertSame('user', $last['role'], 'Les messages doivent finir par un message utilisateur.');
            foreach ($messages as $message) {
                self::assertContains($message['role'], ['system', 'user', 'assistant']);
                self::assertNotSame('', trim($message['content']));
            }
            // Le prompt système est une constante du sujet, sans graine ni
            // valeur variable (règle PROMPT_CACHE.md).
            self::assertStringNotContainsString((string) $task['seed'], $messages[0]['content']);
            // Le gabarit français ne contient pas de donnée personnelle.
            foreach ($messages as $message) {
                self::assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $message['content']);
            }
        }
    }

    public function testConversationAlwaysStartsWithSystemAndEndsWithUserWithValidRoles(): void
    {
        $generator = new SyntheticTaskGenerator();

        // 24 tâches couvrent deux tours complets des 12 sujets.
        foreach ($generator->tasks(24) as $index => $task) {
            $messages = $task['messages'];

            self::assertSame('system', $messages[0]['role'], 'La conversation ouvre toujours par un message system.');
            self::assertSame('user', $messages[array_key_last($messages)]['role'], "La conversation se termine toujours par un message user.");

            foreach ($messages as $message) {
                self::assertContains($message['role'], ['system', 'user', 'assistant'], 'Rôles limités à system, user et assistant.');
            }
        }
    }

    public function testMultiTurnTopicsProduceFourMessageConversations(): void
    {
        $generator = new SyntheticTaskGenerator();

        foreach ($generator->tasks(24) as $task) {
            if (!\in_array($task['topic'], ['suivi_consigne', 'decision_recherche'], true)) {
                continue;
            }

            $roles = array_map(static fn (array $message): string => $message['role'], $task['messages']);

            self::assertSame(
                ['system', 'user', 'assistant', 'user'],
                $roles,
                sprintf('Le sujet multi-tours « %s » doit produire exactement system, user, assistant, user.', $task['topic'])
            );
        }
    }

    public function testSubstitutionLeavesNoTemplatePlaceholders(): void
    {
        $generator = new SyntheticTaskGenerator();

        foreach ($generator->tasks(48) as $task) {
            foreach ($task['messages'] as $message) {
                self::assertStringNotContainsString('{s}', $message['content'], 'Le gabarit {s} doit être substitué.');
                self::assertStringNotContainsString('{n}', $message['content'], 'Le gabarit {n} doit être substitué.');
            }
        }
    }

    public function testUserMessagesStayWithinCallBudgetOf600Characters(): void
    {
        $generator = new SyntheticTaskGenerator();

        foreach ($generator->tasks(48) as $task) {
            foreach ($task['messages'] as $message) {
                if ('user' !== $message['role']) {
                    continue;
                }

                self::assertLessThanOrEqual(
                    600,
                    mb_strlen($message['content']),
                    sprintf('Message utilisateur trop long pour le sujet « %s » (budget d’appel : 600 caractères).', $task['topic'])
                );
            }
        }
    }

    public function testSameIndexReturnsIdenticalTaskIncludingMessages(): void
    {
        $generator = new SyntheticTaskGenerator();

        // Plusieurs index, dont un sujet multi-tours, pour couvrir les deux
        // formes de variantes.
        foreach ([0, 5, 9, 10, 13] as $index) {
            $first = $generator->task($index);
            $second = $generator->task($index);

            self::assertSame($first['topic'], $second['topic'], 'Le sujet est stable pour un même index.');
            self::assertSame($first['seed'], $second['seed'], 'La graine est stable pour un même index.');
            self::assertSame($first['messages'], $second['messages'], 'Les messages sont identiques pour un même index.');
            self::assertSame($first, $second, 'La tâche entière est identique pour un même index.');
        }

        // tasks(5) est identique à lui-même, appel après appel.
        self::assertSame($generator->tasks(5), $generator->tasks(5), 'tasks(5) est déterministe.');
    }
}
