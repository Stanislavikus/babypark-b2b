<?php

namespace App\Enums;

enum SyncPreviewFindingCode: string
{
    case MissingRequiredFieldMapping = 'missing_required_field_mapping';
    case MissingMappedProductValue = 'missing_mapped_product_value';
    case MissingMappedVariantValue = 'missing_mapped_variant_value';
    case MissingOptionMapping = 'missing_option_mapping';
    case MissingCategoryMapping = 'missing_category_mapping';
    case InvalidCategoryMapping = 'invalid_category_mapping';
    case MissingSku = 'missing_sku';
    case MissingName = 'missing_name';
    case PriceUnavailable = 'price_unavailable';
    case PriceConfigurationError = 'price_configuration_error';
    case AttributeSetUnconfigured = 'attribute_set_unconfigured';
    case AttributeSetInvalid = 'attribute_set_invalid';
    case MappedFieldAbsentFromSelectedSet = 'mapped_field_absent_from_selected_set';
    case RoutingFieldMappingNotSupported = 'routing_field_mapping_not_supported';
    case EffectiveMappingExternalKeyConflict = 'effective_mapping_external_key_conflict';
    case InvalidConfigurableAttribute = 'invalid_configurable_attribute';
    case ExternalOptionMissingOrStale = 'external_option_missing_or_stale';
    case NoConfigurableDimension = 'no_configurable_dimension';
    case DuplicateConfigurableCombination = 'duplicate_configurable_combination';
    case NoSellableVariant = 'no_sellable_variant';
    case ConfigurableVariantsIncomplete = 'configurable_variants_incomplete';
    case AdobeWeightUnitMismatch = 'adobe_weight_unit_mismatch';

    public function messageKey(): string
    {
        return 'sync.preview.findings.'.$this->value;
    }
}
