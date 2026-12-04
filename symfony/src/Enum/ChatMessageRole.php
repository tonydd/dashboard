<?php

namespace App\Enum;

enum ChatMessageRole: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
