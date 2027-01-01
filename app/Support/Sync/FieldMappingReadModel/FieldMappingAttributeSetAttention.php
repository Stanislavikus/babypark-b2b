<?php

namespace App\Support\Sync\FieldMappingReadModel;

final readonly class FieldMappingAttributeSetAttention
{
    public function __construct(
        public string $adobeProductAttributeSetId,
        public int $providerAttributeSetId,
        public string $label,
        public bool $effectiveExternalKeyConflict,
    ) {}
}
