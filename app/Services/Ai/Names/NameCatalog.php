<?php

namespace App\Services\Ai\Names;

use App\Enums\AttributeDataType;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\LocalizedProductField;
use App\Models\Brand;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\TranslationStateResolver;
use App\Services\Sync\FieldDefinitionOptionCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Products of a workspace as the name process sees them. Reads only. */
final class NameCatalog
{
    /** A long text, a price, a date or a link has no place in a name. */
    private const FIELD_TYPES = [
        AttributeDataType::Text, AttributeDataType::Number, AttributeDataType::Decimal, AttributeDataType::Select, AttributeDataType::MultiSelect,
    ];

    public function __construct(
        private readonly ContentLocaleResolver $locales,
        private readonly FieldDefinitionOptionCatalog $options,
        private readonly TranslationStateResolver $states,
    ) {}

    /**
     * Fields a rule may use: short values of a product or its variants, except those the platform hides from buyers.
     *
     * @return array<string, FieldDefinition> by code
     */
    public function fields(?Workspace $workspace): array
    {
        return FieldDefinition::query()
            ->where(static fn ($query) => $query->whereNull('workspace_id')
                ->when($workspace !== null, static fn ($query) => $query->orWhere('workspace_id', $workspace->id)))
            ->where('status', AttributeStatus::Active)
            ->whereIn('data_type', self::FIELD_TYPES)
            // Parts of every name already.
            ->whereNotIn('code', ['model', 'color'])
            ->whereHas('fieldBindings', self::allowed(...))
            ->get()
            ->sortBy(static fn (FieldDefinition $definition): string => mb_strtolower($definition->localizedLabel()))
            ->keyBy('code')
            ->all();
    }

    /**
     * @param  list<int>|null  $ids
     * @param  list<string>  $codes  fields the rules use
     * @return list<NameProduct> newest first
     */
    public function products(Workspace $workspace, int $limit, ?array $ids = null, array $codes = []): array
    {
        $products = Product::query()
            ->where('workspace_id', $workspace->id)
            ->when($ids !== null, static fn ($query) => $query->whereKey($ids))
            ->with('brand:id,name')
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'workspace_id', 'name', 'sku', 'brand_id', 'barcode_ean', 'name_translations']);
        $keys = $products->modelKeys();
        $models = $this->values('model', static fn (array $bindings): Collection => ProductFieldValue::query()
            ->whereIn('field_binding_id', $bindings)->whereIn('product_id', $keys)->pluck('value_text', 'product_id'));
        $colors = $this->colors($keys, $this->locales->primary($workspace));
        [$fields, $variantFields] = $this->fieldValues($keys, array_intersect_key($this->fields($workspace), array_flip($codes)));
        $variants = ProductVariant::query()->whereIn('product_id', $keys)->orderBy('id')->get(['id', 'product_id', 'sku', 'barcode_ean'])->groupBy('product_id');
        $sources = $this->sources($keys);
        $locales = $this->locales->enabled($workspace);
        $provenance = ProductLocalizedValueProvenance::query()
            ->whereIn('product_id', $keys)
            ->where('field', LocalizedProductField::Name)
            ->get(['product_id', 'locale', 'origin', 'source_locale', 'source_hash'])
            ->groupBy('product_id');

        return $products->map(fn (Product $product): NameProduct => self::withVariants(
            new NameProduct(
                key: (string) $product->id,
                name: (string) $product->name,
                brand: $product->brand?->name,
                model: $models->get($product->id),
                sku: $product->sku,
                codes: array_values(array_filter([$product->barcode_ean, ...($sources[$product->id]['codes'] ?? [])], filled(...))),
                source: $sources[$product->id]['name'] ?? null,
                values: $this->storedNames($product, $locales, $provenance->get($product->id, collect())->keyBy('locale')),
                fields: $fields[$product->id] ?? [],
            ),
            $variants->get($product->id, collect()),
            $variantFields,
            $colors,
        ))->values()->all();
    }

    /**
     * A value common to all variants belongs to the product. Values that differ leave the common name and go to the names
     * of the variants.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @param  array<int, array<string, NameField>>  $fields  by variant
     * @param  array<int, string>  $colors  by variant
     */
    private static function withVariants(NameProduct $product, Collection $variants, array $fields, array $colors): NameProduct
    {
        $colors = array_intersect_key($colors, $variants->keyBy('id')->all());
        $common = $product->fields;
        // A value that some variants lack is not common to them.
        $differ = static fn (array $texts): bool => $texts !== [] && (count(array_unique($texts)) > 1 || count($texts) < $variants->count());
        $axes = $differ($colors) ? ['color' => array_values(array_unique($colors))] : [];
        $byCode = [];
        foreach ($variants as $variant) {
            foreach ($fields[$variant->id] ?? [] as $code => $field) {
                $byCode[$code][$variant->id] = $field;
            }
        }
        foreach ($byCode as $code => $values) {
            if (isset($product->fields[$code])) {
                $values += array_fill_keys($variants->modelKeys(), $product->fields[$code]);
            }
            $texts = array_map(static fn (NameField $field): string => $field->text, $values);
            if ($differ($texts)) {
                $axes[$code] = array_values(array_unique($texts));
                $byCode[$code] = $values;
                unset($common[$code]);
            } else {
                $common[$code] = reset($values);
            }
        }
        $names = $axes === [] || $product->original() === null ? [] : $variants->map(static fn (ProductVariant $variant): NameProduct => new NameProduct(...[
            ...get_object_vars($product),
            'key' => (string) $variant->id,
            'sku' => $variant->sku,
            'codes' => array_values(array_filter([...$product->codes, $product->sku, $variant->barcode_ean], filled(...))),
            'colors' => isset($colors[$variant->id]) ? [$colors[$variant->id]] : [],
            // A stored name belongs to the product.
            'values' => [],
            'source' => $product->original(),
            'fields' => [...$common, ...array_filter(array_map(static fn (array $values): ?NameField => $values[$variant->id] ?? null, array_intersect_key($byCode, $axes)))],
            'axes' => $axes,
            'isVariant' => true,
        ]))->values()->all();

        return new NameProduct(...[
            ...get_object_vars($product),
            'colors' => array_values(array_unique($colors)),
            'fields' => $common,
            'axes' => $axes,
            'variants' => $names,
        ]);
    }

    /** @param Builder<FieldBinding> $query */
    private static function allowed(Builder $query): void
    {
        $query->where('status', AttributeStatus::Active)
            ->where('storage_type', AttributeStorageType::Dynamic)
            ->whereIn('object_type', [FieldObjectType::Product, FieldObjectType::ProductVariant])
            // A field the shop has made itself starts hidden and has no switch: putting it into a rule is the shop's decision.
            ->where(static fn (Builder $query) => $query->where('visibility_settings->b2b', true)->orWhereNotNull('workspace_id'));
    }

    /**
     * @param  list<int>  $products
     * @param  array<string, FieldDefinition>  $definitions  by code
     * @return array{0: array<int, array<string, NameField>>, 1: array<int, array<string, NameField>>} by product, by variant
     */
    private function fieldValues(array $products, array $definitions): array
    {
        if ($definitions === []) {
            return [[], []];
        }
        $byId = array_column($definitions, null, 'id');
        $bindings = FieldBinding::query()->whereIn('field_definition_id', array_keys($byId))->where(self::allowed(...))->pluck('field_definition_id', 'id');
        $read = function (Collection $rows, string $owner) use ($bindings, $byId): array {
            $result = [];
            foreach ($rows as $row) {
                $definition = $byId[$bindings[$row->field_binding_id]];
                $field = $this->field($definition, $row->value_text, $row->value_num, $row->value_jsonb);
                if ($field !== null) {
                    $result[$row->{$owner}][$definition->code] = $field;
                }
            }

            return $result;
        };

        return [
            $read(ProductFieldValue::query()->whereIn('field_binding_id', $bindings->keys())->whereIn('product_id', $products)->get(), 'product_id'),
            $read(VariantFieldValue::query()->whereIn('field_binding_id', $bindings->keys())
                ->whereIn('variant_id', ProductVariant::query()->select('id')->whereIn('product_id', $products))->get(), 'variant_id'),
        ];
    }

    private function field(FieldDefinition $definition, ?string $text, ?string $number, ?array $json): ?NameField
    {
        $languages = NameSettings::languages();
        if (in_array($definition->data_type, [AttributeDataType::Number, AttributeDataType::Decimal], true)) {
            $number = $number ?? $text;
            if (! is_numeric($number)) {
                return null;
            }
            $number = str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;

            return new NameField($number, array_map(
                static fn (string $locale): string => $locale === 'en' ? $number : str_replace('.', ',', $number),
                array_combine($languages, $languages),
            ));
        }
        if (in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)) {
            $chosen = array_values(array_filter($text !== null ? [$text] : (array) $json, is_string(...)));
            $labels = [];
            foreach ((array) ($definition->validation_rules['options'] ?? []) as $option) {
                $labels[$option['code'] ?? ''] = array_filter((array) ($option['labels'] ?? []), filled(...));
            }
            $texts = [];
            foreach ($languages as $locale) {
                $words = array_filter(array_map(static fn (string $code): ?string => $labels[$code][$locale] ?? null, $chosen));
                if ($chosen !== [] && count($words) === count($chosen)) {
                    $texts[$locale] = implode(', ', $words);
                }
            }

            return $chosen === [] ? null : new NameField(
                $texts[$languages[0]] ?? implode(', ', array_map(fn (string $code): string => $this->options->localizedOptionLabel($definition, $code, $languages[0]), $chosen)),
                $texts,
            );
        }
        $texts = $definition->is_localizable ? array_filter((array) $json, static fn (mixed $value): bool => is_string($value) && filled($value)) : [];
        $text = $texts[$languages[0]] ?? $text ?? (reset($texts) ?: null);

        return blank($text) ? null : new NameField(trim($text), $texts);
    }

    /**
     * Texts of the price list kept with the records of data sources. The current name of a source is not used:
     * it can be a name this platform has sent there.
     *
     * @param  list<int>  $products
     * @return array<int, array{name: string, codes: list<string>}>
     */
    private function sources(array $products): array
    {
        $result = [];
        $records = SourceRecord::query()
            ->whereIn('product_id', $products)
            // A record with a parent describes one variant.
            ->whereNull('parent_external_id')
            ->orderBy('first_seen_at')->orderBy('id')
            ->get(['id', 'product_id', 'source_snapshot']);
        foreach ($records as $record) {
            $snapshot = (array) $record->source_snapshot;
            $name = $snapshot['origin_supplier_name'] ?? null;
            if (is_string($name) && filled($name)) {
                $result[$record->product_id] ??= [
                    'name' => $name,
                    'codes' => array_values(array_filter(
                        [$snapshot['origin_supplier_code'] ?? null, $snapshot['origin_barcode'] ?? null],
                        static fn (mixed $code): bool => is_string($code) && filled($code),
                    )),
                ];
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $locales
     * @param  Collection<string, ProductLocalizedValueProvenance>  $provenance  by language
     * @return array<string, NameValue>
     */
    private function storedNames(Product $product, array $locales, Collection $provenance): array
    {
        $texts = (array) $product->name_translations;
        $values = [];
        foreach ($locales as $locale) {
            $row = $provenance->get($locale);
            $values[$locale] = new NameValue(
                (string) ($texts[$locale] ?? ''),
                $this->states->resolve($texts, $locale, $row?->only(['source_locale', 'source_hash'])),
                $row?->origin,
            );
        }

        return $values;
    }

    /** @return list<string> */
    public function brands(Workspace $workspace): array
    {
        return Brand::query()->where('workspace_id', $workspace->id)->pluck('name')->all();
    }

    public function count(Workspace $workspace): int
    {
        return Product::query()->where('workspace_id', $workspace->id)->count();
    }

    /**
     * @param  list<int>  $products
     * @return array<int, string> variant => label
     */
    private function colors(array $products, string $locale): array
    {
        $definition = FieldDefinition::query()->where('code', 'color')->first();

        return $this->values('color', static fn (array $bindings): Collection => VariantFieldValue::query()
            ->whereIn('field_binding_id', $bindings)
            ->whereIn('variant_id', ProductVariant::query()->select('id')->whereIn('product_id', $products))
            ->pluck('value_text', 'variant_id'))
            ->filter()
            ->map(fn (string $code): string => $definition === null ? $code : $this->options->localizedOptionLabel($definition, $code, $locale))
            ->all();
    }

    /**
     * @param  callable(list<string>): Collection<int, mixed>  $read
     * @return Collection<int, mixed>
     */
    private function values(string $code, callable $read): Collection
    {
        $bindings = FieldBinding::query()->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->pluck('id')->all();

        return $bindings === [] ? collect() : $read($bindings);
    }
}
