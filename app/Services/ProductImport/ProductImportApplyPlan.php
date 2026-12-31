<?php

namespace App\Services\ProductImport;

final class ProductImportApplyPlan
{
    /**
     * @param  list<string>  $notAppliedFieldCodes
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
    ) {}

    public function canApply(): bool
    {
        return $this->willCreate + $this->willFill > 0;
    }
}
