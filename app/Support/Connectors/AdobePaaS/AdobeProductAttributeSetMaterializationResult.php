<?php

namespace App\Support\Connectors\AdobePaaS;

final readonly class AdobeProductAttributeSetMaterializationResult
{
    /**
     * @param  array<string, int>  $skipReasonCounts
     * @param  array<string, int>  $unsupportedFrontendInputCounts
     */
    public function __construct(
        public int $definitionsCreated,
        public int $definitionsExisting,
        public int $bindingsCreated,
        public int $bindingsExisting,
        public int $mappingsCreated,
        public int $mappingsExisting,
        public int $optionMappingsCreated,
        public int $productTypesCreated,
        public int $placementsCreated,
        public int $skipped,
        public array $skipReasonCounts,
        public array $unsupportedFrontendInputCounts,
    ) {}

    public function plannedCreates(): int
    {
        return $this->definitionsCreated
            + $this->bindingsCreated
            + $this->mappingsCreated
            + $this->optionMappingsCreated;
    }
}
