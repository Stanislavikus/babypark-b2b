<?php

namespace App\Services\Sources\Records;

use App\Enums\SourceRecordOutcome;
use App\Models\SourceRecord;

final readonly class SourceRecordUpsertResult
{
    public function __construct(
        public SourceRecordOutcome $outcome,
        public SourceRecord $record,
    ) {}
}
