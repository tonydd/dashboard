<?php

namespace App\Service\Distill;

/**
 * Persistance de l'état de distillation dans des fichiers JSON privés.
 *
 * Pourquoi des fichiers et non la table `KeyValue` de l'application : cet état
 * n'est pas de l'état applicatif du tableau de bord mais le journal d'un jeu de
 * données externe, qui doit rester hors de la base métier, être purgé ou
 * archivé indépendamment, et ne jamais être mélangé à des tables écrites par
 * l'application. Pourquoi pas SQLite (prévu par le cahier des charges) :
 * l'extension pdo_sqlite n'est pas compilée dans l'image PHP du projet.
 *
 * Le répertoire d'état est privé (0700) et chaque fichier est écrit de façon
 * atomique (fichier temporaire, synchronisation, renommage).
 */
final class CheckpointStore
{
    public function __construct(
        private readonly DistillSettings $settings,
        private readonly string $projectDir,
    ) {
    }

    public function stateDirectory(): string
    {
        return $this->absolute($this->settings->stateDir());
    }

    public function outputDirectory(): string
    {
        return $this->absolute($this->settings->outputDir());
    }

    public function load(string $targetDate): DayState
    {
        $path = $this->pathFor($targetDate);
        if (!is_file($path)) {
            return new DayState($targetDate);
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('État de distillation illisible.');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('État de distillation corrompu.');
        }

        return new DayState(
            (string) ($data['target_date_local'] ?? $targetDate),
            is_array($data['turns'] ?? null) ? $data['turns'] : [],
            is_array($data['run'] ?? null) ? $data['run'] : [],
        );
    }

    public function save(DayState $state): void
    {
        $directory = $this->stateDirectory();
        $this->ensurePrivateDirectory($directory);
        $payload = [
            'target_date_local' => $state->targetDate,
            'updated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'run' => $state->run,
            'turns' => $state->turns,
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($encoded === false) {
            throw new \RuntimeException('Encodage de l\'état de distillation impossible.');
        }
        $this->writeAtomically($this->pathFor($state->targetDate), $encoded."\n");
    }

    /**
     * Journées comportant encore du travail (tour en attente ou résultat
     * enseignant sans rejeu local), de la plus ancienne à la plus récente.
     *
     * @return array<int, string>
     */
    public function incompleteDays(): array
    {
        $directory = $this->stateDirectory();
        if (!is_dir($directory)) {
            return [];
        }
        $days = [];
        foreach (glob($directory.'/*.json') ?: [] as $path) {
            $name = basename($path, '.json');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $name)) {
                continue;
            }
            if ($this->load($name)->hasPendingWork()) {
                $days[] = $name;
            }
        }
        sort($days);

        return $days;
    }

    private function pathFor(string $targetDate): string
    {
        return $this->stateDirectory().'/'.$targetDate.'.json';
    }

    private function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? rtrim($path, '/') : rtrim($this->projectDir, '/').'/'.trim($path, '/');
    }

    private function ensurePrivateDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Création du répertoire d\'état impossible.');
        }
        @chmod($directory, 0700);
    }

    private function writeAtomically(string $path, string $contents): void
    {
        $temporary = $path.'.tmp-'.bin2hex(random_bytes(6));
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Écriture de l\'état de distillation impossible.');
        }
        try {
            fwrite($handle, $contents);
            fflush($handle);
            if (function_exists('fsync')) {
                fsync($handle);
            }
        } finally {
            fclose($handle);
        }
        @chmod($temporary, 0600);
        if (!rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Remplacement atomique de l\'état de distillation impossible.');
        }
    }
}
