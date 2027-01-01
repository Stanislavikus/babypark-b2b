<?php

namespace App\Services\Catalog\Preparation;

use App\Enums\AttributeDataType;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\ProductFieldValue;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\Ai\Names\NameResult;
use App\Services\Fields\Exceptions\DynamicFieldCurrentValueMismatchException;
use App\Services\Fields\Exceptions\InvalidFieldValuePayloadException;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use Illuminate\Support\Collection;

/**
 * Characteristics a supplier name states: the model, the colour and the words of the shop dictionary that have a field.
 * Only empty fields are filled. A value that is not in the list of a field is left out, the list is never extended here.
 */
final class PreparedFieldValues
{
    private const string MODEL = 'model';

    private const string COLOR = 'color';

    public function __construct(private readonly GovernedDynamicFieldValueWriter $writer) {}

    /**
     * @param  list<NameResult>  $results
     * @return array<int, array<string, array{target: string, id: int, binding: string, locale: string|null, value: mixed}>> by product
     */
    public function plan(Workspace $workspace, array $results): array
    {
        $words = [];
        foreach ($results as $result) {
            $words[(int) $result->product->key] = $this->words($result);
        }
        $words = array_filter($words);
        if ($words === []) {
            return [];
        }

        $bindings = $this->bindings($workspace, array_values(array_unique(array_merge(...array_map(array_keys(...), array_values($words))))));
        $variants = ProductVariant::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->whereIn('product_id', array_keys($words))->get(['id', 'product_id'])->groupBy('product_id');
        $taken = $this->taken($workspace, $bindings, array_keys($words), $variants->flatten(1)->pluck('id')->all());
        $plans = [];

        foreach ($words as $productId => $fields) {
            foreach ($fields as $code => $rows) {
                $binding = $bindings->get($code);
                if ($binding === null) {
                    continue;
                }

                $own = $variants->get($productId, collect());
                $isVariant = $binding->object_type === FieldObjectType::ProductVariant;
                // The name speaks of one variant: with several of them it is unknown of which.
                if ($isVariant && $own->count() !== 1) {
                    continue;
                }

                $id = $isVariant ? (int) $own->first()->id : $productId;
                if (isset($taken[$binding->id][$id])) {
                    continue;
                }

                foreach ($this->values($binding->fieldDefinition, $rows) as $locale => $value) {
                    $plans[$productId]['field.'.$code.($locale === '' ? '' : '.'.$locale)] = [
                        'target' => $binding->object_type->value, 'id' => $id, 'binding' => (string) $binding->id,
                        'locale' => $locale === '' ? null : $locale, 'value' => $value,
                    ];
                }
            }
        }

        return $plans;
    }

    /** @param array{target: string, id: int, binding: string, locale: string|null, value: mixed} $value */
    public function fill(Workspace $workspace, array $value): bool
    {
        try {
            $this->writer->setIfCurrentValue(
                (string) $workspace->id, FieldObjectType::from($value['target']), $value['id'], $value['binding'], null, $value['value'], $value['locale'],
            );
        } catch (DynamicFieldCurrentValueMismatchException|InvalidFieldValuePayloadException) {
            // Filled meanwhile, or not a value of this field, like "01" for a number: the other values must not suffer.
            return false;
        }

        return true;
    }

    /** @param array{target: string, id: int, binding: string, locale: string|null, value: mixed} $value */
    public function clear(Workspace $workspace, array $value): bool
    {
        try {
            $this->writer->clearIfCurrentValue(
                (string) $workspace->id, FieldObjectType::from($value['target']), $value['id'], $value['binding'], $value['value'], $value['locale'],
            );
        } catch (DynamicFieldCurrentValueMismatchException) {
            return false;
        }

        return true;
    }

    /** @return array<string, list<array{found: string, id: string, words: array<string, string>}>> by code of a field */
    private function words(NameResult $result): array
    {
        $facts = $result->facts;
        $words = [];

        if (filled($facts->model) && $facts->isModelClear) {
            $words[self::MODEL][] = ['found' => $facts->model, 'id' => '', 'words' => []];
        }
        if ($facts->color !== null) {
            $words[self::COLOR][] = ['found' => (string) $facts->originalColor, 'id' => $facts->color['base'] ?: $facts->color['id'], 'words' => []];
        }
        foreach ($facts->values as $row) {
            if ($row['field'] !== '') {
                $words[$row['field']][] = ['found' => $row['found'], 'id' => $row['id'], 'words' => array_filter($row['words'], filled(...))];
            }
        }

        // A value that tells variants apart belongs to their structure.
        return array_diff_key($words, $result->product->axes, $result->product->differing);
    }

    /**
     * @param  list<array{found: string, id: string, words: array<string, string>}>  $rows
     * @return array<string, mixed> language, or '' for a field without languages => value
     */
    private function values(FieldDefinition $definition, array $rows): array
    {
        if ($definition->data_type === AttributeDataType::Select || $definition->data_type === AttributeDataType::MultiSelect) {
            $codes = array_map(fn (array $row): ?string => $this->option($definition, $row), $rows);
            $codes = array_values(array_unique($codes));
            if (in_array(null, $codes, true)) {
                return [];
            }

            return $definition->data_type === AttributeDataType::MultiSelect ? ['' => $codes] : (count($codes) === 1 ? ['' => $codes[0]] : []);
        }

        // Two words for one text or number: which of them is meant is for a person to say.
        if (count($rows) !== 1) {
            return [];
        }
        $row = $rows[0];

        return match (true) {
            $definition->data_type === AttributeDataType::Text && $definition->is_localizable => $row['words'],
            $definition->data_type === AttributeDataType::Text => ['' => $row['found']],
            in_array($definition->data_type, [AttributeDataType::Number, AttributeDataType::Decimal], true) && is_numeric($row['found']) => ['' => $row['found']],
            default => [],
        };
    }

    /** @param array{found: string, id: string, words: array<string, string>} $row */
    private function option(FieldDefinition $definition, array $row): ?string
    {
        $options = (array) ($definition->validation_rules['options'] ?? []);
        $texts = array_map(mb_strtolower(...), [$row['found'], ...array_values($row['words'])]);
        $matches = [];

        foreach ($options as $option) {
            if ($row['id'] !== '' && ($option['code'] ?? null) === $row['id']) {
                return $row['id'];
            }
            if (array_intersect(array_map(static fn (mixed $label): string => mb_strtolower((string) $label), (array) ($option['labels'] ?? [])), $texts) !== []) {
                $matches[] = (string) $option['code'];
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * @param  list<string>  $codes
     * @return Collection<string, FieldBinding> by code; a field of both levels is filled in the product
     */
    private function bindings(Workspace $workspace, array $codes): Collection
    {
        $own = static fn ($query) => $query->whereNull('workspace_id')->orWhere('workspace_id', $workspace->id);

        return FieldBinding::withoutWorkspaceScope()
            ->where($own)
            ->where('status', AttributeStatus::Active)
            ->where('storage_type', AttributeStorageType::Dynamic)
            ->whereIn('object_type', [FieldObjectType::Product, FieldObjectType::ProductVariant])
            ->whereHas('fieldDefinition', static fn ($query) => $query->withoutGlobalScopes()->where($own)->whereIn('code', $codes)->where('status', AttributeStatus::Active))
            ->with(['fieldDefinition' => static fn ($query) => $query->withoutGlobalScopes()])
            ->get()
            ->sortBy(static fn (FieldBinding $binding): int => $binding->object_type === FieldObjectType::Product ? 1 : 0)
            ->keyBy(static fn (FieldBinding $binding): string => $binding->fieldDefinition->code);
    }

    /**
     * @param  Collection<string, FieldBinding>  $bindings
     * @param  list<int>  $products
     * @param  list<int>  $variants
     * @return array<string, array<int, true>> binding => products or variants that have a value
     */
    private function taken(Workspace $workspace, Collection $bindings, array $products, array $variants): array
    {
        $taken = [];
        $ids = $bindings->pluck('id')->all();

        foreach ([[ProductFieldValue::class, 'product_id', $products], [VariantFieldValue::class, 'variant_id', $variants]] as [$model, $column, $owners]) {
            foreach ($model::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('field_binding_id', $ids)->whereIn($column, $owners)->get(['field_binding_id', $column]) as $row) {
                $taken[$row->field_binding_id][(int) $row->{$column}] = true;
            }
        }

        return $taken;
    }
}
