<?php

namespace App\Enums;

enum SourceRecordOutcome: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case Changed = 'changed';
    case Archived = 'archived';
    case Restored = 'restored';
    case Conflict = 'conflict';
}
