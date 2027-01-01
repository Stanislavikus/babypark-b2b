<?php

namespace App\Services\Ai\Attributes;

use App\Enums\AttributeDataType;
use App\Enums\AttributeStatus;
use App\Models\FieldDefinition;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Services\ProductStructure\NoCharacteristics;
use App\Support\Fields\MeasureUnits;

/** The characteristics of a product type, read from the field matrix: nobody composes this list by hand. */
final class AttributeFields
{
    public const string GROUP = 'characteristics';

    public function __construct(private readonly NoCharacteristics $none) {}

    /**
     * Only what the card of a product shows as well: nothing from the archive, every characteristic once, also when it is placed
     * for the product and for its variants. A list without values is left out, because nothing could be chosen from it.
     * The default type holds the fields of all types. While a shop has other types, a product of the default one is not decided
     * yet, and only the common fields of the platform are looked for: «ISOFIX» is no question about a rain cover.
     *
     * @return list<AttributeField>
     */
    public function of(ProductType $type, ?string $locale = null): array
    {
        $none = $this->none->codes((string) $type->workspace_id);
        $isUndecided = $type->is_default && ProductType::query()->where('is_default', false)->where('status', 'active')->exists();

        $products = $type->is_default ? [] : array_values(array_filter((array) $type->localized_labels, is_string(...)));

        $fields = ProductTypeFieldPlacement::query()
            ->where('product_type_id', $type->id)
            ->whereHas('fieldBinding', static fn ($binding) => $binding->where('field_group', self::GROUP)->where('status', AttributeStatus::Active)
                ->whereHas('fieldDefinition', static fn ($definition) => $definition->where('status', AttributeStatus::Active)
                    ->when($isUndecided, static fn ($common) => $common->whereNull('workspace_id'))))
            ->whereHas('groupPlacement.attributeGroup', static fn ($group) => $group->where('status', 'active'))
            ->with('fieldBinding.fieldDefinition')
            ->orderBy('sort_order')
            // The same order every time: another order would be another request, paid again.
            ->orderBy('id')
            ->get()
            ->map(static fn (ProductTypeFieldPlacement $placement): AttributeField => self::field($placement->fieldBinding->fieldDefinition, (bool) $placement->required_for_completeness, $products, $locale))
            ->reject(static fn (AttributeField $field): bool => $field->options === [] && in_array($field->type, [AttributeDataType::Select->value, AttributeDataType::MultiSelect->value], true))
            ->reject(static fn (AttributeField $field): bool => isset($none[$field->code]))
            ->unique('code')
            ->values()
            ->all();

        return self::withEnds($fields);
    }

    /** @param list<string> $products names of the product type */
    public static function field(FieldDefinition $definition, bool $isRequired, array $products, ?string $locale = null): AttributeField
    {
        $options = [];
        foreach ((array) ($definition->validation_rules['options'] ?? []) as $key => $option) {
            $code = (string) (is_array($option) ? ($option['code'] ?? $key) : $key);
            $labels = is_array($option) ? (array) ($option['labels'] ?? []) : [];
            $options[$code] = is_array($option)
                ? (string) ($labels[$locale ?? app()->getLocale()] ?? reset($labels) ?: ($option['label'] ?? $code))
                : (string) $option;
        }

        $isNumber = in_array($definition->data_type, AttributeDataType::measurable(), true);

        return new AttributeField(
            code: (string) $definition->code,
            label: $definition->localizedLabel($locale),
            type: $definition->data_type->value,
            required: $isRequired,
            options: $options,
            unit: $definition->measureUnit(),
            tolerance: $definition->automaticTolerancePercent(),
            safety: (bool) $definition->is_safety,
            otherMeasures: array_values(array_filter((array) $definition->other_measures, is_string(...))),
            part: $isNumber && $options === [] ? MeasuredPart::names(array_filter((array) $definition->localized_labels, is_string(...)), $definition->measureUnit(), $products) : [],
            limited: $isNumber && $options === [] ? MeasuredPart::limited(array_filter((array) $definition->localized_labels, is_string(...)), $definition->measureUnit(), $products) : [],
        );
    }

    /**
     * Tells every plain number which ends of a range other fields of the same measure keep.
     *
     * @param  list<AttributeField>  $fields
     * @return list<AttributeField>
     */
    private static function withEnds(array $fields): array
    {
        $family = static fn (AttributeField $field): ?string => $field->isNumber() && $field->options === [] && $field->unit !== null ? MeasureUnits::family($field->unit) : null;
        $ends = [];
        foreach ($fields as $field) {
            $end = NumberMeaning::limit($field);
            if ($end !== null && $family($field) !== null) {
                $ends[$family($field)][$end] = $end;
            }
        }

        return array_map(static fn (AttributeField $field): AttributeField => NumberMeaning::limit($field) === null && isset($ends[$family($field) ?? ''])
            ? $field->withEndsElsewhere(array_values($ends[$family($field)])) : $field, $fields);
    }
}
