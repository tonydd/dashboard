<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\ImportedTaskLoader;
use PHPUnit\Framework\TestCase;

/**
 * Chargement des tâches écrites à la main (JSONL) pour le mode « fill » :
 * validation stricte de chaque ligne, graine dérivée du sujet, et refus
 * fail-closed du fichier entier dès qu'une ligne est fautive.
 */
final class ImportedTaskLoaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/distill-imports-test-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') ?: [] as $path) {
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($this->root);
    }

    private function rrmdir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $entry) {
            is_dir($entry) ? $this->rrmdir($entry) : @unlink($entry);
        }
        @rmdir($dir);
    }

    /** Écrit un fichier JSONL de tâches et renvoie son chemin. */
    private function writeTaskFile(string $name, string $content): string
    {
        $path = $this->root.'/'.$name;
        file_put_contents($path, $content);

        return $path;
    }

    /** Une tâche manuelle valide, sous forme de ligne JSONL. */
    private function validLine(?string $topic = 'manuel_test', ?int $seed = 12): string
    {
        return json_encode([
            'topic' => $topic,
            'seed' => $seed,
            'messages' => [
                ['role' => 'system', 'content' => 'Tu es un assistant de test écrit à la main.'],
                ['role' => 'user', 'content' => 'Question manuelle de test ?'],
            ],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function testLoadReturnsValidTaskWithExplicitSeed(): void
    {
        $path = $this->writeTaskFile('taches.jsonl', $this->validLine("manuel_recherche", 42)."\n");

        $tasks = (new ImportedTaskLoader())->load([$path]);

        self::assertCount(1, $tasks);
        self::assertSame('manuel_recherche', $tasks[0]['topic']);
        self::assertSame(42, $tasks[0]['seed'], 'La graine explicite est conservée telle quelle.');
        self::assertSame('system', $tasks[0]['messages'][0]['role']);
        self::assertSame('user', $tasks[0]['messages'][1]['role']);
        self::assertNotSame('', trim((string) $tasks[0]['messages'][0]['content']));
    }

    public function testDefaultSeedIsDerivedDeterministicallyFromTopic(): void
    {
        $fileA = $this->writeTaskFile('a.jsonl', $this->validLine('manuel_meme_sujet', null)."\n");
        $fileB = $this->writeTaskFile('b.jsonl', $this->validLine('manuel_meme_sujet', null)."\n");
        // Un autre sujet donne normalement une graine différente (le contrat
        // est la dérivation, pas l'unicité : on vérifie la formule).
        $expected = 1 + crc32('manuel_meme_sujet') % 97;

        $loaded = (new ImportedTaskLoader())->load([$fileA]);
        $reloaded = (new ImportedTaskLoader())->load([$fileB]);

        self::assertSame($expected, $loaded[0]['seed'], 'Graine dérivée : 1 + crc32(topic) % 97.');
        self::assertSame($loaded[0]['seed'], $reloaded[0]['seed'], 'Un même sujet donne la même graine dérivée.');
    }

    public function testMultiTurnConversationIsAccepted(): void
    {
        $line = json_encode([
            'topic' => 'manuel_multi_tours',
            'seed' => 5,
            'messages' => [
                ['role' => 'system', 'content' => 'Système.'],
                ['role' => 'user', 'content' => 'Premier tour.'],
                ['role' => 'assistant', 'content' => 'Réponse intermédiaire.'],
                ['role' => 'user', 'content' => 'Relance du tour suivant.'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('multi.jsonl', $line."\n");

        $tasks = (new ImportedTaskLoader())->load([$path]);

        self::assertCount(1, $tasks);
        self::assertCount(4, $tasks[0]['messages']);
        self::assertSame(['role', 'content'], array_keys($tasks[0]['messages'][2]));
    }

    public function testBlankLinesAreIgnored(): void
    {
        $content = "\n\n   \n".$this->validLine('manuel_espaces', 3)."\n\n\t\n";
        $path = $this->writeTaskFile('espaces.jsonl', $content);

        $tasks = (new ImportedTaskLoader())->load([$path]);

        self::assertCount(1, $tasks, 'Les lignes vides ne comptent pas comme des tâches.');
        self::assertSame('manuel_espaces', $tasks[0]['topic']);
    }

    public function testConcatenatesFilesInOrder(): void
    {
        $first = $this->writeTaskFile('1.jsonl', $this->validLine('manuel_premier', 1)."\n");
        $second = $this->writeTaskFile('2.jsonl', $this->validLine('manuel_second', 2)."\n");

        $tasks = (new ImportedTaskLoader())->load([$first, $second]);

        self::assertCount(2, $tasks);
        self::assertSame(['manuel_premier', 'manuel_second'], array_column($tasks, 'topic'), 'Les fichiers sont concaténés dans l\'ordre fourni.');
        self::assertSame([1, 2], array_column($tasks, 'seed'));
    }

    public function testMissingFileThrowsReadableError(): void
    {
        $path = $this->root.'/inexistant.jsonl';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Fichier de tâches illisible : '.$path);

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testInvalidJsonIsRejectedWithLineNumber(): void
    {
        $path = $this->writeTaskFile('casse.jsonl', '{pas du json}'."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : JSON invalide');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testEmptyTopicIsRejected(): void
    {
        $line = json_encode(['seed' => 1, 'messages' => [['role' => 'system', 'content' => 's'], ['role' => 'user', 'content' => 'u']]], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('sans-topic.jsonl', $line."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : topic manquant ou vide');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testEmptyOrNonListMessagesAreRejected(): void
    {
        $line = json_encode(['topic' => 'manuel_messages', 'messages' => 'pas une liste'], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('messages.jsonl', $line."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : messages doit être une liste non vide');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testUnknownRoleIsRejected(): void
    {
        $line = json_encode(['topic' => 'manuel_role', 'messages' => [['role' => 'outil', 'content' => 'x'], ['role' => 'user', 'content' => 'u']]], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('role.jsonl', $line."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : rôle invalide (system, user ou assistant)');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testEmptyMessageContentIsRejected(): void
    {
        $line = json_encode(['topic' => 'manuel_vide', 'messages' => [['role' => 'system', 'content' => 's'], ['role' => 'user', 'content' => '   ']]], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('vide.jsonl', $line."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : contenu de message vide');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testFirstMessageMustBeSystem(): void
    {
        $line = json_encode(['topic' => 'manuel_premier', 'messages' => [['role' => 'user', 'content' => 'u'], ['role' => 'user', 'content' => 'u2']]], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('premier.jsonl', $line."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : le premier message doit être system');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testLastMessageMustBeUser(): void
    {
        $line = json_encode(['topic' => 'manuel_dernier', 'messages' => [['role' => 'system', 'content' => 's'], ['role' => 'assistant', 'content' => 'a']]], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('dernier.jsonl', $line."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : le dernier message doit être user');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testNonPositiveSeedIsRejected(): void
    {
        $line = json_encode(['topic' => 'manuel_seed', 'seed' => 0, 'messages' => [['role' => 'system', 'content' => 's'], ['role' => 'user', 'content' => 'u']]], JSON_UNESCAPED_UNICODE);
        $path = $this->writeTaskFile('seed.jsonl', $line."\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($path.':1 : seed doit être un entier positif');

        (new ImportedTaskLoader())->load([$path]);
    }

    public function testEmptyFileIsRejected(): void
    {
        $path = $this->writeTaskFile('vide.jsonl', "\n\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Aucune tâche dans le fichier : '.$path);

        (new ImportedTaskLoader())->load([$path]);
    }
}
