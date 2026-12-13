<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fusion des niveaux de chat standard/deep/research en un seul niveau « local ».
 *
 * - chat_default_modes : les sélections historiques « local:standard »,
 *   « local:deep », « local:research » deviennent « local ».
 * - chat_meta_engines, chat_shopping_levels, chat_reply_length_profiles,
 *   chat_stage_timings, chat_reply_tokens_rolling : la clé « local » est
 *   créée à partir de « deep » (repli « standard », puis « research ») quand
 *   elle est absente. Les clés historiques ne sont PAS supprimées : la
 *   distillation (rejeu) et les messages anciens les lisent encore.
 */
final class Version20261213193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Merge chat levels standard/deep/research into local in the per-level KeyValue entries';
    }

    public function up(Schema $schema): void
    {
        $conn = $this->connection;

        // chat_default_modes : valeur = JSON {userId: sélection} ; les
        // sélections local:standard/local:deep/local:research -> local.
        $row = $conn->fetchAssociative(
            "SELECT value FROM key_value WHERE key_name = 'chat_default_modes'",
        );
        if (is_string($row['value'] ?? null)) {
            $value = json_decode($row['value'], true);
            if (is_array($value)) {
                $changed = false;
                foreach ($value as $userId => $selection) {
                    if (in_array($selection, ['local:standard', 'local:deep', 'local:research'], true)) {
                        $value[$userId] = 'local';
                        $changed = true;
                    }
                }
                if ($changed) {
                    $conn->update('key_value', ['value' => json_encode($value)], ['key_name' => 'chat_default_modes']);
                }
            }
        }

        // Entrées indexées par niveau : copie deep -> local (repli standard,
        // puis research) quand « local » est absent. Sûr sur table vide ou
        // partiellement remplie : la ligne absente est simplement ignorée.
        // Exception : chat_meta_engines est imbriqué par moteur
        // ({moteur: {niveau: bool}}), la copie se fait moteur par moteur.
        $perLevelKeys = [
            'chat_shopping_levels',
            'chat_reply_length_profiles',
            'chat_stage_timings',
            'chat_reply_tokens_rolling',
        ];
        foreach ($perLevelKeys as $keyName) {
            $row = $conn->fetchAssociative(
                'SELECT value FROM key_value WHERE key_name = ?',
                [$keyName],
            );
            if (!is_string($row['value'] ?? null)) {
                continue;
            }
            $value = json_decode($row['value'], true);
            if (!is_array($value) || array_key_exists('local', $value)) {
                continue;
            }
            $source = null;
            foreach (['deep', 'standard', 'research'] as $fallback) {
                if (array_key_exists($fallback, $value)) {
                    $source = $value[$fallback];
                    break;
                }
            }
            if ($source === null) {
                continue;
            }
            // Insertion en tête pour garder « local » devant les niveaux historiques.
            $value = ['local' => $source] + $value;
            $conn->update('key_value', ['value' => json_encode($value)], ['key_name' => $keyName]);
        }

        $row = $conn->fetchAssociative(
            "SELECT value FROM key_value WHERE key_name = 'chat_meta_engines'",
        );
        if (is_string($row['value'] ?? null)) {
            $value = json_decode($row['value'], true);
            if (is_array($value)) {
                $changed = false;
                foreach ($value as $engineId => $levels) {
                    if (!is_array($levels) || array_key_exists('local', $levels)) {
                        continue;
                    }
                    foreach (['deep', 'standard', 'research'] as $fallback) {
                        if (array_key_exists($fallback, $levels)) {
                            $value[$engineId] = ['local' => $levels[$fallback]] + $levels;
                            $changed = true;
                            break;
                        }
                    }
                }
                if ($changed) {
                    $conn->update('key_value', ['value' => json_encode($value)], ['key_name' => 'chat_meta_engines']);
                }
            }
        }
    }

    /**
     * Pas de restauration : la fusion est un changement sémantique (un seul
     * niveau « local » remplace trois niveaux), et les clés historiques
     * standard/deep/research restent présentes en base telles quelles.
     */
    public function down(Schema $schema): void
    {
        // no-op
    }
}
