<?php

namespace App\Exception;

/**
 * Levée quand le navigateur a fermé la connexion pendant un flux SSE de
 * génération : permet d'arrêter proprement la génération côté serveur.
 */
final class ChatClientDisconnectedException extends \RuntimeException
{
}
