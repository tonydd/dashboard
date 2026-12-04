<?php

namespace App\Enum;

enum ChatMessageStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Done = 'done';
    case Error = 'error';
}
