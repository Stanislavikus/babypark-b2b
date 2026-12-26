<?php

namespace App\Enums;

enum SourceRecordIntakeState: string
{
    case Queued = 'queued';
    case Baseline = 'baseline';
    case Dismissed = 'dismissed';
}
