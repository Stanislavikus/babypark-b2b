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
    case PriceOwnedBySource = 'price_owned_by_source';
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
    case MeasureUnitMismatch = 'measure_unit_mismatch';
    case MeasureUnitUnknown = 'measure_unit_unknown';
    case ShippingWeightMappedTwice = 'shipping_weight_mapped_twice';
    case AdobeWeightUnitMismatch = 'adobe_weight_unit_mismatch';
    case AdobeCreateRequiredAttributesMissing = 'adobe_create_required_attributes_missing';
    case AdobeCreateAttributeOptionInvalid = 'adobe_create_attribute_option_invalid';
    case AdobeCreateAttributeSetUnavailable = 'adobe_create_attribute_set_unavailable';
    case AdobeCreateAttributeMetadataIncomplete = 'adobe_create_attribute_metadata_incomplete';
    case MalformedImageCollection = 'malformed_image_collection';
    case MalformedImageDeclaration = 'malformed_image_declaration';

    public function messageKey(): string
    {
        return 'sync.preview.findings.'.$this->value;
    }
}
