<?php

namespace App\Support\Sync\FieldMappingReadModel;

final readonly class FieldMappingAvailableSet
{
    public function __construct(
        public string $adobeProductAttributeSetId,
        public int $providerAttributeSetId,
        public string $label,
    ) {}
}
