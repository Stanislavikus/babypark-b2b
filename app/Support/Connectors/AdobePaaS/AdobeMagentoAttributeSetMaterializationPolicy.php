<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Support\Sync\FieldMappingGlobalScopeExternalKeyPolicy;

final class AdobeMagentoAttributeSetMaterializationPolicy
{
    /** @var list<string> */
    private const SYSTEM_ATTRIBUTE_PREFIXES = [
        'custom_design',
        'giftcard_',
        'links_',
        'msrp',
        'samples_',
    ];

    /** @var list<string> */
    private const SYSTEM_ATTRIBUTE_EXACT = [
        'category_ids',
        'created_at',
        'entity_id',
        'gift_message_available',
        'has_options',
        'image',
        'is_system',
        'media_gallery',
        'news_from_date',
        'news_to_date',
        'options_container',
        'page_layout',
        'price_type',
        'price_view',
        'quantity_and_stock_status',
        'required_options',
        'row_id',
        'shipment_type',
        'sku_type',
        'small_image',
        'swatch_image',
        'tax_class_id',
        'thumbnail',
        'updated_at',
        'url_path',
        'visibility',
        'weight_type',
    ];

    /** @var list<string> */
    private const CANONICAL_PLATFORM_FIELD_CODES = [
        'name',
        'description',
        'short_description',
        'sku',
        'status',
        'price',
        'weight',
        'net_weight',
        'gross_weight',
        'meta_title',
        'meta_description',
        'meta_keyword',
        'url',
        'url_key',
        'color',
        'manufacturer',
    ];

    public function isSystemOrExcludedAttribute(string $externalFieldKey): bool
    {
        if (AdobeProductProviderManagedAttributes::isProviderManaged($externalFieldKey)) {
            return true;
        }

        if (FieldMappingGlobalScopeExternalKeyPolicy::isGlobalScopeOnly($externalFieldKey)) {
            return true;
        }

        if (in_array($externalFieldKey, self::SYSTEM_ATTRIBUTE_EXACT, true)) {
            return true;
        }

        foreach (self::SYSTEM_ATTRIBUTE_PREFIXES as $prefix) {
            if (str_starts_with($externalFieldKey, $prefix)) {
                return true;
            }
        }

        return str_starts_with($externalFieldKey, 'meta_');
    }

    public function resolvePlatformFieldCode(string $workspaceId, string $externalFieldKey, SyncConfiguration $configuration): ?string
    {
        $mapping = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->where('external_field_key', $externalFieldKey)
            ->whereNull('adobe_product_attribute_set_id')
            ->first();

        if ($mapping === null) {
            $mapping = FieldMapping::withoutWorkspaceScope()
                ->where('sync_configuration_id', $configuration->id)
                ->where('external_field_key', $externalFieldKey)
                ->whereNotNull('adobe_product_attribute_set_id')
                ->first();
        }

        if ($mapping === null) {
            return null;
        }

        $binding = FieldBinding::withoutWorkspaceScope()
            ->whereKey($mapping->field_binding_id)
            ->with('fieldDefinition')
            ->first();

        $definition = $binding?->fieldDefinition;

        if (! $definition instanceof FieldDefinition) {
            return null;
        }

        if ($definition->scope === AttributeScope::PlatformLibrary
            || in_array($definition->code, self::CANONICAL_PLATFORM_FIELD_CODES, true)) {
            return $definition->code;
        }

        return null;
    }

    /**
     * @return array{data_type:?AttributeDataType,reason:?string}
     */
    public function resolveDataType(ConnectorSchemaSnapshotField $field): array
    {
        $payload = $field->normalized_payload;
        $frontendInput = null;
        $backendType = null;

        if (is_object($payload) && isset($payload->provider_metadata) && is_object($payload->provider_metadata)) {
            $frontendInput = $payload->provider_metadata->frontend_input ?? null;
            $backendType = $payload->provider_metadata->backend_type ?? null;
        }

        if (! is_string($frontendInput) || $frontendInput === '') {
            return $this->resolveFromNormalizedDataType($field);
        }

        return match ($frontendInput) {
            'text' => [
                'data_type' => $backendType === 'decimal' || $backendType === 'price' ? AttributeDataType::Decimal : AttributeDataType::Text,
                'reason' => null,
            ],
            'price' => ['data_type' => AttributeDataType::Decimal, 'reason' => null],
            'textarea' => ['data_type' => AttributeDataType::LongText, 'reason' => null],
            'int' => ['data_type' => AttributeDataType::Number, 'reason' => null],
            'weight', 'decimal' => ['data_type' => AttributeDataType::Decimal, 'reason' => null],
            'boolean', 'yesno' => ['data_type' => AttributeDataType::Boolean, 'reason' => null],
            'date' => ['data_type' => AttributeDataType::Date, 'reason' => null],
            'select' => ['data_type' => AttributeDataType::Select, 'reason' => null],
            'multiselect' => ['data_type' => AttributeDataType::MultiSelect, 'reason' => null],
            default => ['data_type' => null, 'reason' => 'unsupported_frontend_input:'.$frontendInput],
        };
    }

    /**
     * @return array{data_type:?AttributeDataType,reason:?string}
     */
    private function resolveFromNormalizedDataType(ConnectorSchemaSnapshotField $field): array
    {
        $raw = $field->normalized_data_type;
        $normalized = is_string($raw) ? $raw : $raw?->value;

        return match ($normalized) {
            'string', 'text' => ['data_type' => AttributeDataType::Text, 'reason' => null],
            'long_text' => ['data_type' => AttributeDataType::LongText, 'reason' => null],
            'number', 'integer', 'int' => ['data_type' => AttributeDataType::Number, 'reason' => null],
            'decimal', 'float' => ['data_type' => AttributeDataType::Decimal, 'reason' => null],
            'boolean' => ['data_type' => AttributeDataType::Boolean, 'reason' => null],
            'date' => ['data_type' => AttributeDataType::Date, 'reason' => null],
            'select' => ['data_type' => AttributeDataType::Select, 'reason' => null],
            'multi_select', 'multiselect' => ['data_type' => AttributeDataType::MultiSelect, 'reason' => null],
            default => ['data_type' => null, 'reason' => 'missing_snapshot_metadata'],
        };
    }

    public function internalFieldCode(string $externalFieldKey): string
    {
        $code = 'mg_'.$externalFieldKey;

        return mb_strlen($code) > 255 ? mb_substr($code, 0, 255) : $code;
    }

    public function ukrainianLabel(ConnectorSchemaSnapshotField $field, string $externalFieldKey): string
    {
        $payload = $field->normalized_payload;

        if (is_object($payload) && isset($payload->provider_metadata) && is_object($payload->provider_metadata)) {
            $labels = $payload->provider_metadata->frontend_labels ?? null;

            if (is_array($labels)) {
                foreach ($labels as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $store = $item['store_id'] ?? $item['store_code'] ?? null;
                    $label = $item['label'] ?? null;

                    if (! is_string($label) || $label === '') {
                        continue;
                    }

                    if ($store === 0 || $store === '0' || (is_string($store) && str_starts_with(strtolower($store), 'uk'))) {
                        return $label;
                    }
                }
            }
        }

        if (is_string($field->external_label) && $field->external_label !== '') {
            return $field->external_label;
        }

        return $externalFieldKey;
    }
}
