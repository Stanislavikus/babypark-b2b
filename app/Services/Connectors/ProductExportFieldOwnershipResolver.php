<?php

namespace App\Services\Connectors;

use App\Enums\DataSourceType;
use App\Enums\ProductExportFieldOwner;
use App\Models\DataSource;
use App\Models\Product;
use App\Support\Sync\Preview\ProductExecutionAggregate;

final class ProductExportFieldOwnershipResolver
{
    private const array FIELDS = ['status', 'price', 'stock'];

    public function ownerForProduct(Product $product, string $field): ProductExportFieldOwner
    {
        $product->loadMissing('dataSource');

        return $this->ownerForDataSource($product->dataSource, $field);
    }

    public function ownerForAggregate(ProductExecutionAggregate $aggregate, string $field): ProductExportFieldOwner
    {
        if ($aggregate->dataSourceId === null || $aggregate->dataSourceType === null) {
            return ProductExportFieldOwner::Platform;
        }

        $settings = is_array($aggregate->dataSourceSettings) ? $aggregate->dataSourceSettings : [];

        return $this->ownerFromTypeAndSettings($aggregate->dataSourceType, $settings, $field);
    }

    public function platformWrites(Product $product, string $field): bool
    {
        return $this->ownerForProduct($product, $field)->platformWrites();
    }

    public function platformWritesForAggregate(ProductExecutionAggregate $aggregate, string $field): bool
    {
        return $this->ownerForAggregate($aggregate, $field)->platformWrites();
    }

    private function ownerForDataSource(?DataSource $dataSource, string $field): ProductExportFieldOwner
    {
        if ($dataSource === null) {
            return ProductExportFieldOwner::Platform;
        }

        $settings = is_array($dataSource->settings) ? $dataSource->settings : [];

        return $this->ownerFromTypeAndSettings($dataSource->type, $settings, $field);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function ownerFromTypeAndSettings(DataSourceType $type, array $settings, string $field): ProductExportFieldOwner
    {
        if (! in_array($field, self::FIELDS, true)) {
            return ProductExportFieldOwner::Platform;
        }

        if (in_array($type, [DataSourceType::Platform, DataSourceType::File, DataSourceType::Onec], true)) {
            return ProductExportFieldOwner::Platform;
        }

        if ($type !== DataSourceType::Odoo) {
            return ProductExportFieldOwner::Platform;
        }

        $default = match ($field) {
            'status', 'price', 'stock' => ProductExportFieldOwner::Source,
            default => ProductExportFieldOwner::Platform,
        };

        $fieldOwnership = $settings['field_ownership'] ?? null;

        if (! is_array($fieldOwnership)) {
            return $default;
        }

        $raw = $fieldOwnership[$field] ?? null;

        if (! is_string($raw)) {
            return $default;
        }

        return ProductExportFieldOwner::tryFrom($raw) ?? $default;
    }
}
