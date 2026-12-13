<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;

/**
 * Méta-moteur de recherche : source de résultats spécialisée interrogée en HTTP
 * pur (aucun appel LLM). Exécuté uniquement si la planification LLM l'a choisi
 * pour le tour, avec la requête dédiée qu'elle lui attribue. Ses résultats
 * entrent dans le quota du niveau et le budget de contexte déjà en place : un
 * méta-moteur ne coûte pas de jetons, seulement de la latence.
 */
interface ChatMetaEngineInterface
{
    /** Identifiant stable, utilisé par la configuration admin (KeyValue). */
    public function id(): string;

    /** Libellé français affiché dans l'admin « Chat IA ». */
    public function label(): string;

    /**
     * @param string             $query           requête dédiée choisie par le LLM pour ce moteur
     * @param array<int, string> $priorityEngines moteurs et/ou domaines prioritaires configurés
     *                                            (chat_priority_engines)
     *
     * @return array<int, array{title: string, url: string, content: string}>
     */
    public function harvest(string $query, ChatMessageLevel $level, array $priorityEngines): array;

    /**
     * Ce que ce moteur couvre et quand le choisir : phrase unique présentée au
     * LLM dans le prompt de planification (français, sans jargon).
     */
    public function description(): string;
}
