<?php

namespace App\Support\Connectors\AdobePaaS\Command;

final readonly class AdobeProductDesiredState
{
    /**
     * @param  array<string, mixed>  $customAttributes
     * @param  list<string>  $clearedCustomAttributeKeys
     * @param  list<AdobeProductCustomAttributeClearIntent>  $customAttributeClearIntents
     */
    public function __construct(
        public string $productVariantId,
        public string $sku,
        public string $name,
        public int $attributeSetId,
        public string $typeId,
        public int $status,
        public int $visibility,
        public float $price,
        public string $priceCurrency,
        public array $customAttributes,
        public array $clearedCustomAttributeKeys = [],
        public array $customAttributeClearIntents = [],
        public ?float $weight = null,
        public bool $writeStatus = true,
        public bool $forceMagentoCreateDisabledStatus = false,
    ) {}
}
