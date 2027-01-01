<?php

namespace App\Enums;

enum ProductChannelWorkbenchPanelState: string
{
    case NeverChecked = 'never_checked';
    case PreviewQueued = 'preview_queued';
    case PreviewRunning = 'preview_running';
    case PreviewFailed = 'preview_failed';
    case PreviewFresh = 'preview_fresh';
    case PreviewStale = 'preview_stale';
    case LiveQueued = 'live_queued';
    case LiveRunning = 'live_running';
    case LiveCompleted = 'live_completed';
}
