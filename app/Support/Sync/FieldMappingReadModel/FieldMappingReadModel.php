<?php

namespace App\Support\Sync\FieldMappingReadModel;

final readonly class FieldMappingReadModel
{
    /**
     * @param  list<FieldMappingInternalRow>  $internalRows
     * @param  list<DiscoveredExternalFieldChoice>  $discoveredExternalChoices
     * @param  list<FieldMappingAvailableSet>  $availableSets
     * @param  list<FieldMappingEligibleBinding>  $eligibleBindings
     * @param  array<string, list<string>>  $setMemberKeys
     * @param  list<FieldMappingAttributeSetAttention>  $attributeSetAttention
     */
    public function __construct(
        public string $syncConfigurationId,
        public bool $discoveryAvailable,
        public array $internalRows,
        public array $discoveredExternalChoices,
        public array $availableSets = [],
        public array $eligibleBindings = [],
        public array $setMemberKeys = [],
        public array $attributeSetAttention = [],
    ) {}
}
