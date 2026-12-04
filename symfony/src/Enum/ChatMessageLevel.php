<?php

namespace App\Enum;

/**
 * Niveau de génération demandé au LLM local (transmis au middleware via le
 * champ "level", qui applique les paramètres llama.cpp correspondants).
 * Sans effet en mode pro.
 */
enum ChatMessageLevel: string
{
    case Fast = 'fast';
    case Standard = 'standard';
    case Deep = 'deep';
}
