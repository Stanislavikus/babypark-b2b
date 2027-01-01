<?php

namespace Tests\Support;

use App\Models\DataSource;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use App\Services\Sources\Records\SourceRecordHasher;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Services\Sources\Records\SourceRecordUpsertResult;
use Illuminate\Database\QueryException;

final class ThrowOnFirstCallSourceRecordUpserter extends SourceRecordUpserter
{
    private bool $threw = false;

    public function __construct(
        private readonly QueryException $exception,
        SourceRecordHasher $hasher,
        SourceRecordConflictDetector $conflictDetector,
    ) {
        parent::__construct($hasher, $conflictDetector);
    }

    public function upsert(DataSource $dataSource, SourceRecordInput $input): SourceRecordUpsertResult
    {
        if (! $this->threw) {
            $this->threw = true;

            throw $this->exception;
        }

        return parent::upsert($dataSource, $input);
    }
}
