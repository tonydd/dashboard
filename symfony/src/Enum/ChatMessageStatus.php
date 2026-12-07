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
}
