<?php

namespace App\Services\Sources\Odoo\Write;

enum OdooWriteNormalizedOutcome: string
{
    case Applied = 'applied';
    case Unchanged = 'unchanged';
    case Proposed = 'proposed';
    case RejectedStale = 'rejected_stale';
    case RejectedInvalid = 'rejected_invalid';
    case FailedProtocol = 'failed_protocol';
}
