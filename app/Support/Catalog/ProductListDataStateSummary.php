<?php

namespace App\Support\Catalog;

final readonly class ProductListDataStateSummary
{
    /**
     * @param  list<string>  $missing
     */
    public function __construct(
        public int $percentage,
        public string $band,
        public int $redIssueCount,
        public int $yellowIssueCount,
        public array $missing,
    ) {}
}
