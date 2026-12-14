<?php

namespace App\Services\ProductImport;

final class ProductImportApplyRowOutcome
{
    public const RESULT_CREATED = 'created';

    public const RESULT_SKIPPED = 'skipped';

    public const RESULT_CREATED_WITH_WARNINGS = 'created_with_warnings';

    /**
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly int $sourceRow,
        public readonly ?string $sku,
        public readonly string $result,
        public readonly string $reason,
        public readonly array $warnings = [],
        public readonly ?int $productId = null,
    ) {}
}
