<?php

namespace App\Support\Catalog;

final readonly class ProductListDataStateSummary
{
    /**
     * @param  list<string>  $missing
     * @param  list<string>  $missingAttributes  labels of required characteristics of the product type without a value
     * @param  list<string>  $seoMissing  codes of the SEO checks that failed: meta_title, meta_description, description
     */
    public function __construct(
        public int $percentage,
        public string $band,
        public int $redIssueCount,
        public int $yellowIssueCount,
        public array $missing,
        public int $attributesFilled = 0,
        public int $attributesTotal = 0,
        public array $missingAttributes = [],
        public int $seoPercentage = 0,
        public array $seoMissing = [],
    ) {}

    /** A channel may require more than the product type does; the ceiling of ADR-015 holds there too. */
    public function withRequiredDataMissing(): self
    {
        return new self(
            percentage: min($this->percentage, (int) config('product_completeness.incomplete_ceiling')),
            band: 'red',
            redIssueCount: max(1, $this->redIssueCount),
            yellowIssueCount: $this->yellowIssueCount,
            missing: $this->missing,
            attributesFilled: $this->attributesFilled,
            attributesTotal: $this->attributesTotal,
            missingAttributes: $this->missingAttributes,
            seoPercentage: $this->seoPercentage,
            seoMissing: $this->seoMissing,
        );
    }
}
