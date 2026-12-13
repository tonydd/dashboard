<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Factory des méta-moteurs : exécute les moteurs explicitement sélectionnés par
 * la planification LLM (id => requête dédiée), dans l'ordre de la liste
 * injectée, et rend au plus `$slotBudget` sources. Aucune sélection = aucun
 * appel réseau. Les sources méta occupent des slots du quota du niveau (elles
 * ne s'ajoutent pas aux sources de la recherche générale) et un moteur en
 * échec est simplement omis : la recherche web reste la matière par défaut.
 */
final readonly class ChatMetaEngineRegistry
{
    /** Niveaux qui font une recherche web : Assistant passe par la boucle d'outils. */
    private const WEB_LEVELS = ['local'];

    /**
     * Niveaux historiques (lecture seule) : encore acceptés ici pour le replay
     * des messages anciens, qui font une recherche web.
     */
    private const LEGACY_WEB_LEVELS = ['standard', 'deep', 'research'];

    /**
     * Sources retenues par moteur avant répartition : deux suffisent pour que
     * chaque moteur soit représenté sans qu'un domaine bavard remplisse le
     * quota à lui seul.
     */
    private const MAX_PER_ENGINE = 2;

    /**
     * @param list<ChatMetaEngineInterface> $engines ordre d'exécution : les
     *                                              premiers remplissent le quota
     */
    public function __construct(
        private array $engines,
        private KeyValueRepository $keyValues,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Exécute les méta-moteurs choisis par le LLM de planification : chaque
     * entrée de `$selection` associe l'identifiant du moteur à sa requête
     * dédiée. Un moteur absent de la sélection n'est pas appelé.
     *
     * @param array<string, string> $selection id de moteur => requête dédiée choisie par le LLM
     * @param array<int, string>    $priorityEngines moteurs et domaines prioritaires
     *
     * @return array<int, array{title: string, url: string, content: string}>
     */
    public function harvest(array $selection, ChatMessageLevel $level, array $priorityEngines, int $slotBudget): array
    {
        if ($selection === [] || $slotBudget <= 0
            || (!in_array($level->value, self::WEB_LEVELS, true)
                && !in_array($level->value, self::LEGACY_WEB_LEVELS, true))) {
            return [];
        }

        $settings = $this->settings();
        $rowsByEngine = [];
        foreach ($this->engines as $engine) {
            $query = trim((string) ($selection[$engine->id()] ?? ''));
            if ($query === '') {
                continue;
            }
            if (($settings[$engine->id()][$level->value] ?? true) !== true) {
                continue;
            }
            try {
                $rows = $engine->harvest($query, $level, $priorityEngines);
            } catch (\Throwable $e) {
                $this->logger->warning('Méta-moteur en échec, ignoré pour ce tour.', [
                    'engine' => $engine->id(),
                    'exception' => $e,
                ]);

                continue;
            }
            $kept = [];
            foreach ($rows as $row) {
                $url = is_string($row['url'] ?? null) ? $row['url'] : '';
                if ($url === '') {
                    continue;
                }
                $kept[] = [
                    'title' => (string) ($row['title'] ?? $url),
                    'url' => $url,
                    'content' => (string) ($row['content'] ?? ''),
                ];
                if (count($kept) >= self::MAX_PER_ENGINE) {
                    break;
                }
            }
            if ($kept !== []) {
                $rowsByEngine[] = $kept;
            }
        }

        // Répartition équitable, un tour par moteur dans l'ordre de la liste :
        // trois moteurs qui répondent occupent trois slots, la recherche
        // générale garde les places restantes du quota.
        $sources = [];
        $seenUrls = [];
        $rank = 0;
        while (count($sources) < $slotBudget) {
            $progress = false;
            foreach ($rowsByEngine as $rows) {
                if (!isset($rows[$rank])) {
                    continue;
                }
                $url = $rows[$rank]['url'];
                if (isset($seenUrls[$url])) {
                    continue;
                }
                $seenUrls[$url] = true;
                $sources[] = $rows[$rank];
                $progress = true;
                if (count($sources) >= $slotBudget) {
                    break;
                }
            }
            if (!$progress) {
                break;
            }
            ++$rank;
        }

        return $sources;
    }

    /**
     * Réglages d'activation par moteur et par niveau (admin « Chat IA »,
     * défaut : actif sur le niveau fusionné et les niveaux de recherche
     * historiques).
     *
     * @return array<string, array<string, bool>>
     */
    public function settings(): array
    {
        $stored = $this->keyValues->getValue(KeyValueKey::ChatMetaEngines);
        $stored = is_array($stored) ? $stored : [];
        $settings = [];
        foreach ($this->engines as $engine) {
            foreach (['local', 'standard', 'deep', 'research', 'assistant'] as $levelName) {
                // Défaut actif pour tous les niveaux qui font une recherche web,
                // y compris les niveaux historiques rejoués (distillation).
                $default = in_array($levelName, [...self::WEB_LEVELS, ...self::LEGACY_WEB_LEVELS], true);
                $value = $stored[$engine->id()][$levelName] ?? null;
                $settings[$engine->id()][$levelName] = $value === null ? $default : (bool) $value;
            }
        }

        return $settings;
    }

    /**
     * @param array<string, array<string, mixed>> $matrix activation demandée, indexée par identifiant de moteur
     */
    public function saveSettings(array $matrix): void
    {
        $stored = $this->keyValues->getValue(KeyValueKey::ChatMetaEngines);
        $stored = is_array($stored) ? $stored : [];
        $settings = [];
        foreach ($this->engines as $engine) {
            $row = is_array($matrix[$engine->id()] ?? null) ? $matrix[$engine->id()] : [];
            // Seuls les niveaux sélectionnables sont pilotés par l'admin.
            foreach (['local', 'assistant'] as $levelName) {
                $settings[$engine->id()][$levelName] = (bool) ($row[$levelName] ?? false);
            }
            // Niveaux historiques (rejeu de distillation) : réglage existant
            // conservé tel quel, actif par défaut comme avant la fusion.
            foreach (self::LEGACY_WEB_LEVELS as $levelName) {
                $existing = $stored[$engine->id()][$levelName] ?? null;
                $settings[$engine->id()][$levelName] = $existing === null ? true : (bool) $existing;
            }
        }

        $this->keyValues->setValue(KeyValueKey::ChatMetaEngines, $settings);
    }

    /**
     * Moteurs disponibles, dans l'ordre d'exécution (admin « Chat IA »).
     *
     * @return array<int, array{id: string, label: string}>
     */
    public function engines(): array
    {
        $engines = [];
        foreach ($this->engines as $engine) {
            $engines[] = ['id' => $engine->id(), 'label' => $engine->label()];
        }

        return $engines;
    }

    /**
     * Catalogue des moteurs activés pour ce niveau, dans l'ordre de la liste
     * injectée : présenté au LLM dans le prompt de planification.
     *
     * @return array<int, array{id: string, label: string, description: string}>
     */
    public function available(ChatMessageLevel $level): array
    {
        $settings = $this->settings();
        $available = [];
        foreach ($this->engines as $engine) {
            if (($settings[$engine->id()][$level->value] ?? true) !== true) {
                continue;
            }
            $available[] = [
                'id' => $engine->id(),
                'label' => $engine->label(),
                'description' => $engine->description(),
            ];
        }

        return $available;
    }
}
