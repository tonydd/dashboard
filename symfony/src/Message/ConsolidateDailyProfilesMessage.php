<?php

namespace App\Message;

/**
 * Demande de consolidation nocturne des profils mémorisés du chat : reprend
 * les échanges de la journée écoulée, utilisateur par utilisateur, et réécrit
 * le profil durable (ChatUserProfile). Consommé sur le transport async.
 */
final readonly class ConsolidateDailyProfilesMessage
{
}
