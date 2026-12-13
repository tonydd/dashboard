<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;

/**
 * Méta-moteur de recherche : source de résultats spécialisée interrogée en HTTP
 * pur (aucun appel LLM), branchée sur le pool de ChatResearchService::searchWeb().
 * Ses résultats entrent dans le quota du niveau et le budget de contexte déjà en
 * place : un méta-moteur ne coûte pas de jetons, seulement de la latence.
 */
interface ChatMetaEngineInterface
{
    /** Identifiant stable, utilisé par la configuration admin (KeyValue). */
    public function id(): string;

    /** Libellé français affiché dans l'admin « Chat IA ». */
    public function label(): string;

    /**
     * @param array<int, string> $queries         requêtes web planifiées, la plus importante en premier
     * @param array<int, string> $priorityEngines moteurs et/ou domaines prioritaires configurés
     *                                            (chat_priority_engines)
     *
     * @return array<int, array{title: string, url: string, content: string}>
     */
    public function harvest(array $queries, ChatMessageLevel $level, array $priorityEngines): array;
}
