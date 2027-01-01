<?php

namespace App\Enums;

enum SourceSyncCursorState: string
{
    case Idle = 'idle';
    case Running = 'running';
    case AuthFailed = 'auth_failed';
    case Error = 'error';
    case Paused = 'paused';
}
