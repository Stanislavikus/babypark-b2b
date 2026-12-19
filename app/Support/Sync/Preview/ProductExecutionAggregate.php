<?php

namespace App\Support\Sync\Preview;

use App\Enums\DataSourceType;

final readonly class ProductExecutionAggregate
{
    /**
     * @param  array<string, MappedFieldValue>  $productValues  keyed by field_binding_id
     * @param  list<ProductVariantExecutionSlice>  $variants
     */
    public function __construct(
        public string $productId,
        public array $productValues,
        public array $variants,
        public int $sellableVariantCount,
        public ProductExecutionImageInput $imageInput,
        public ?int $categoryId = null,
        public ?float $grossWeightKg = null,
        public ?float $netWeightKg = null,
        public ?string $dataSourceId = null,
        public ?DataSourceType $dataSourceType = null,
        /** @var array<string, mixed>|null */
        public ?array $dataSourceSettings = null,
    ) {}

    public function hasSellableVariants(): bool
    {
        return $this->sellableVariantCount > 0;
    }

    public function hasMultipleSellableVariants(): bool
    {
        return $this->sellableVariantCount > 1;
    }

    /**
     * @param  list<string>  $bindingIds
     */
    public function restrictedToBindings(array $bindingIds): self
    {
        $allowed = array_fill_keys($bindingIds, true);

        $productValues = array_intersect_key($this->productValues, $allowed);

        $variants = array_map(
            static function (ProductVariantExecutionSlice $variant) use ($allowed): ProductVariantExecutionSlice {
                return new ProductVariantExecutionSlice(
                    variantId: $variant->variantId,
                    values: array_intersect_key($variant->values, $allowed),
                    resolvedPrice: $variant->resolvedPrice,
                    priceResolutionStatus: $variant->priceResolutionStatus,
                );
            },
            $this->variants,
        );

        return new self(
            productId: $this->productId,
            productValues: $productValues,
            variants: $variants,
            sellableVariantCount: $this->sellableVariantCount,
            imageInput: $this->imageInput,
            categoryId: $this->categoryId,
            grossWeightKg: $this->grossWeightKg,
            netWeightKg: $this->netWeightKg,
            dataSourceId: $this->dataSourceId,
            dataSourceType: $this->dataSourceType,
            dataSourceSettings: $this->dataSourceSettings,
        );
    }
}
