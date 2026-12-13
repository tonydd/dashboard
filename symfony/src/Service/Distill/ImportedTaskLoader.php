<?php

namespace App\Service\Distill;

/**
 * Charge des tâches écrites à la main pour le mode « fill » : elles
 * s'exécutent avant les tâches synthétiques générées et consomment le même
 * quota du modèle enseignant.
 *
 * Rien n'est lu en base : le contenu vient uniquement des fichiers fournis par
 * l'exploitant, qui répond de ce qu'il y écrit (aucun caviardage n'est
 * appliqué ici). Une ligne invalide refuse le fichier entier avant tout appel
 * externe : le run ne peut pas partir à moitié sur une faute de frappe.
 *
 * Contrat d'une ligne (JSONL, une tâche par ligne) :
 *
 *   {"topic": "manuel_recherche_web", "seed": 12,
 *    "messages": [{"role": "system", "content": "..."},
 *                 {"role": "user", "content": "..."}]}
 *
 * - `topic` : étiquette non vide, reprise telle quelle dans l'enregistrement ;
 * - `seed` : entier positif facultatif, dérivé du sujet s'il est absent (la
 *   clé de reprise dépend du sujet, de la graine et des messages) ;
 * - `messages` : rôles `system|user|assistant`, commence par `system` et se
 *   termine par `user` (contrat de `DistillRecordValidator`).
 *
 * @phpstan-type SyntheticTask array{topic: string, seed: int, messages: array<int, array{role: string, content: string}>}
 */
final class ImportedTaskLoader
{
    private const ROLES = ['system', 'user', 'assistant'];

    /**
     * @param array<int, string> $paths
     *
     * @return array<int, SyntheticTask>
     */
    public function load(array $paths): array
    {
        $tasks = [];
        foreach ($paths as $path) {
            foreach ($this->loadFile((string) $path) as $task) {
                $tasks[] = $task;
            }
        }

        return $tasks;
    }

    /**
     * @return array<int, SyntheticTask>
     */
    private function loadFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException('Fichier de tâches illisible : '.$path);
        }

        $tasks = [];
        $lines = explode("\n", (string) file_get_contents($path));
        foreach ($lines as $offset => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row)) {
                throw $this->invalid($path, $offset + 1, 'JSON invalide');
            }
            $tasks[] = $this->task($path, $offset + 1, $row);
        }

        if ($tasks === []) {
            throw new \InvalidArgumentException('Aucune tâche dans le fichier : '.$path);
        }

        return $tasks;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return SyntheticTask
     */
    private function task(string $path, int $lineNumber, array $row): array
    {
        $topic = $row['topic'] ?? null;
        if (!is_string($topic) || trim($topic) === '') {
            throw $this->invalid($path, $lineNumber, 'topic manquant ou vide');
        }

        $messages = $row['messages'] ?? null;
        if (!is_array($messages) || $messages === [] || !array_is_list($messages)) {
            throw $this->invalid($path, $lineNumber, 'messages doit être une liste non vide');
        }

        $normalized = [];
        foreach ($messages as $message) {
            $role = is_array($message) ? ($message['role'] ?? null) : null;
            $content = is_array($message) ? ($message['content'] ?? null) : null;
            if (!is_string($role) || !in_array($role, self::ROLES, true)) {
                throw $this->invalid($path, $lineNumber, 'rôle invalide (system, user ou assistant)');
            }
            if (!is_string($content) || trim($content) === '') {
                throw $this->invalid($path, $lineNumber, 'contenu de message vide');
            }
            $normalized[] = ['role' => $role, 'content' => $content];
        }

        if ($normalized[0]['role'] !== 'system') {
            throw $this->invalid($path, $lineNumber, 'le premier message doit être system');
        }
        if ($normalized[array_key_last($normalized)]['role'] !== 'user') {
            throw $this->invalid($path, $lineNumber, 'le dernier message doit être user');
        }

        $seed = $row['seed'] ?? (1 + crc32($topic) % 97);
        if (!is_int($seed) || $seed < 1) {
            throw $this->invalid($path, $lineNumber, 'seed doit être un entier positif');
        }

        return ['topic' => $topic, 'seed' => $seed, 'messages' => $normalized];
    }

    private function invalid(string $path, int $lineNumber, string $reason): \InvalidArgumentException
    {
        return new \InvalidArgumentException(sprintf('%s:%d : %s', $path, $lineNumber, $reason));
    }
}
