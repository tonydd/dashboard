<?php

namespace App\Exception;

/**
 * Génération annulée par l'utilisateur (bouton Stop) : levée par la boucle
 * d'événements de ChatStreamService au premier point d'émission (token ou
 * étape) après détection du statut Stopped posé par l'endpoint d'annulation,
 * elle déroule toute la pile de génération sans passer pour une erreur.
 */
final class ChatGenerationStopped extends \RuntimeException
{
}
