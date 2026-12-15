<?php

namespace App\Scheduler\Message;

/**
 * Resynchronisation périodique de la configuration du middleware LLM : relit
 * GET /admin/config, met à jour le snapshot ChatLlmProfiles et journalise en
 * warning tout écart avec le snapshot précédent (changement fait hors admin,
 * ex. édition directe de llm-config.json sur home-server). Logique dans
 * ChatAdminService::syncConfig(), partagée avec la commande app:chat:config:sync.
 */
final class ChatConfigSyncMessage
{
}