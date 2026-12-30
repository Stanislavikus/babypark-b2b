<?php

namespace App\Services\Ai\Attributes;

use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;

/** The characteristics of a product type, read from the field matrix: nobody composes this list by hand. */
final class AttributeFields
{
    public const string GROUP = 'characteristics';

    /** @return list<AttributeField> */
    public function of(ProductType $type, ?string $locale = null): array
    {
        return ProductTypeFieldPlacement::query()
            ->where('product_type_id', $type->id)
            ->whereHas('fieldBinding', static fn ($binding) => $binding->where('field_group', self::GROUP))
            ->with('fieldBinding.fieldDefinition')
            ->orderBy('sort_order')
            ->get()
            ->map(static function (ProductTypeFieldPlacement $placement) use ($locale): AttributeField {
                $definition = $placement->fieldBinding->fieldDefinition;
                $options = [];
                foreach ((array) ($definition->validation_rules['options'] ?? []) as $key => $option) {
                    $code = (string) (is_array($option) ? ($option['code'] ?? $key) : $key);
                    $labels = is_array($option) ? (array) ($option['labels'] ?? []) : [];
                    $options[$code] = is_array($option)
                        ? (string) ($labels[$locale ?? app()->getLocale()] ?? reset($labels) ?: ($option['label'] ?? $code))
                        : (string) $option;
                }

                return new AttributeField(
                    code: (string) $definition->code,
                    label: $definition->localizedLabel($locale),
                    type: $definition->data_type->value,
                    required: (bool) $placement->required_for_completeness,
                    options: $options,
                    unit: $definition->measureUnit(),
                    tolerance: $definition->automaticTolerancePercent(),
                );
            })
            ->values()
            ->all();
    }
}
