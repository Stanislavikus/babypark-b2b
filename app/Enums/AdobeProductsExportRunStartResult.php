<?php

namespace App\Enums;

enum AdobeProductsExportRunStartResult: string
{
    case Started = 'started';
    case NotAllowed = 'not_allowed';
    case Blocked = 'blocked';
    case Failed = 'failed';
}
