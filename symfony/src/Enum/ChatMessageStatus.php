<?php

namespace App\Enum;

enum ChatMessageStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    // Modèle local indisponible : la génération sera automatiquement relancée.
    case Waiting = 'waiting';
    case Done = 'done';
    case Error = 'error';
    // Génération annulée par l'utilisateur (bouton Stop) : le texte partiel
    // déjà streamé est conservé, statut terminal.
    case Stopped = 'stopped';
}
