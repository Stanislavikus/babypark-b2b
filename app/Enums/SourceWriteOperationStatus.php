<?php

namespace App\Enums;

enum SourceWriteOperationStatus: string
{
    case Pending = 'pending';
    case Applied = 'applied';
    case Unchanged = 'unchanged';
    case Proposed = 'proposed';
    case RejectedStale = 'rejected_stale';
    case RejectedInvalid = 'rejected_invalid';
    case Failed = 'failed';
}
