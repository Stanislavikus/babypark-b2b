<?php

namespace App\Enums;

enum SourceWriteOperationType: string
{
    case SetName = 'set_name';
    case SetStatus = 'set_status';
}
