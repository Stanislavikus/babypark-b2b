<?php

namespace App\Services\ProductImport;

final class ProductImportApplyPlan
{
    /**
     * @param  list<string>  $notAppliedFieldCodes
     * @param  int  $willFill  products that are there and get something
     * @param  int  $skipUncertain  rows about a product nobody can be sure of
     * @param  int  $heldValues  values that are not clear: no unit, other words in the cell, two rows that disagree
     * @param  int  $questions  values about safety: a person confirms them
     * @param  array{fields: array<string, string>, rows: array<int, array{int, string}>}  $seen  what the plan was made for
     */
    public function __construct(
        public readonly int $willCreate,
        public readonly int $skipErrors,
        public readonly int $skipNoSku,
        public readonly int $skipSkuExists,
        public readonly int $skipFileDuplicate,
        public readonly int $brandUnresolved,
        public readonly int $categoryUnresolved,
        public readonly array $notAppliedFieldCodes,
        public readonly int $willFill = 0,
        public readonly int $skipUncertain = 0,
        public readonly int $heldValues = 0,
        public readonly int $questions = 0,
        public readonly int $foreign = 0,
        public readonly array $seen = ['fields' => [], 'rows' => []],
    ) {}

    /** A file about products that are there fills them; drafts of the others are made only when a person says so. */
    public function createsByDefault(): bool
    {
        return $this->seen['rows'] === [];
    }

    /** Changes when the catalogue, a field or the file has changed since a person looked. */
    public function stamp(): string
    {
        return hash('xxh128', json_encode([$this->seen, $this->willCreate, $this->willFill, $this->heldValues, $this->questions], JSON_THROW_ON_ERROR));
    }

    public function canApply(): bool
    {
        return $this->willCreate + $this->willFill + $this->questions > 0;
    }
}
