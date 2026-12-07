<?php

namespace App\Scheduler\Message;

/**
 * Sweep périodique des générations chat fantômes : clôt les messages assistant
 * restés en pending/running/waiting alors que le worker qui les traitait a été
 * interrompu (redémarrage, kill), pour libérer le verrou de génération de
 * l'utilisateur.
 */
final class ChatStaleGenerationSweepMessage
{
}
