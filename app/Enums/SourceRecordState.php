<?php

namespace App\Enums;

enum SourceRecordState: string
{
    case Active = 'active';
    case Archived = 'archived';
    case Missing = 'missing';
}
