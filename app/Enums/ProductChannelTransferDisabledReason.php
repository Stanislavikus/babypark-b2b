<?php

namespace App\Enums;

enum ProductChannelTransferDisabledReason: string
{
    case NotChecked = 'not_checked';
    case Stale = 'stale';
    case ActiveRun = 'active_run';
    case SetupBarrier = 'setup_barrier';
    case LiveUnsupported = 'live_unsupported';
    case NothingReady = 'nothing_ready';
    case NoPermission = 'no_permission';
}
