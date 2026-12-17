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

    public function existingTotal(): int
    {
        return $this->definitionsExisting
            + $this->bindingsExisting
            + $this->mappingsExisting;
    }

    public function systemSkipCount(): int
    {
        return ($this->skipReasonCounts['system_or_reserved'] ?? 0)
            + ($this->skipReasonCounts['canonical_binding_missing'] ?? 0)
            + ($this->skipReasonCounts['missing_snapshot_metadata'] ?? 0)
            + ($this->skipReasonCounts['lineage_missing'] ?? 0);
    }

    public function unsupportedTypeSkipCount(): int
    {
        $fromReasons = 0;
        foreach ($this->skipReasonCounts as $reason => $count) {
            if (str_starts_with($reason, 'unsupported_frontend_input:')) {
                $fromReasons += $count;
            }
        }

        return $fromReasons + array_sum($this->unsupportedFrontendInputCounts);
    }

    public function conflictSkipCount(): int
    {
        return ($this->skipReasonCounts['global_mapping_exists'] ?? 0)
            + ($this->skipReasonCounts['mapping_conflict'] ?? 0);
    }
}
