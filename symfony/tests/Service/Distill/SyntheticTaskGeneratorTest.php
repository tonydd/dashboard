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

        self::assertCount(6, array_values(array_unique($topics)), 'Les 6 sujets attendus sont couverts par la rotation.');
        foreach ($topics as $topic) {
            self::assertContains($topic, ['recherche_web', 'croisement_sources', 'redaction_fr', 'classification', 'resume', 'entites']);
        }
        // Rotation : la 7e tâche retombe sur le sujet de la 1re.
        self::assertSame($topics[0], $topics[6]);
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
                self::assertContains($message['role'], ['system', 'user']);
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

    public function testSameIndexAlwaysProducesSameSeedAndTopic(): void
    {
        $generator = new SyntheticTaskGenerator();

        $first = $generator->task(7);
        $second = $generator->task(7);

        self::assertSame($first['seed'], $second['seed']);
        self::assertSame($first['topic'], $second['topic']);
    }
}
