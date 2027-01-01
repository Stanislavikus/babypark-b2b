<?php

namespace App\Services\ProductImport;

final class ProductImportApplyRowOutcome
{
    public const RESULT_CREATED = 'created';

    /** The product was there already: its empty characteristics were filled. */
    public const RESULT_FILLED = 'filled';

    /** Nothing is written yet: a person confirms the values on the page of characteristics. */
    public const RESULT_ASKED = 'asked';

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
        public readonly int $filled = 0,
        public readonly int $asked = 0,
    ) {}
}
