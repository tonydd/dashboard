<?php

namespace App\Scheduler\Message;

/**
 * Sweep périodique de la mémoire chat : retrouve les réponses assistant
 * terminées sans résumé depuis plus d'1h et dispatche un SummarizeChatMessage
 * pour chacune (la commande app:chat:summarize force la génération immédiate).
 */
final class ChatMemorySweepMessage
{
}
