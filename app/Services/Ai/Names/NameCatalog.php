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
use App\Models\ProductCharacteristicPage;
use App\Models\ProductFieldValue;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\ProductType;
use App\Models\ProductVariant;
use App\Models\ProductVariantAxis;
use App\Models\SourceRecord;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\Ai\Attributes\PageRole;
use App\Services\Catalog\Brands\BrandAddress;
use App\Services\Catalog\Brands\BrandSiteRules;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\TranslationStateResolver;
use App\Services\ProductStructure\ForeignFields;
use App\Services\ProductStructure\ProductTypeByCategory;
use App\Services\Sync\FieldDefinitionOptionCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;

/** Products of a workspace as the name process sees them. Reads only. */
final class NameCatalog
{
    /** A long text, a price, a date or a link has no place in a name. */
    private const FIELD_TYPES = [
        AttributeDataType::Text, AttributeDataType::Number, AttributeDataType::Decimal, AttributeDataType::Select, AttributeDataType::MultiSelect,
    ];

    /** Of one brand, so the answer does not depend on what else was asked for. */
    private const NEIGHBOURS = 1000;

    public function __construct(
        private readonly ContentLocaleResolver $locales,
        private readonly FieldDefinitionOptionCatalog $options,
        private readonly TranslationStateResolver $states,
        private readonly ForeignFields $foreign,
    ) {}

    /**
     * Fields a rule may use: short values of a product or its variants, except those the platform hides from buyers.
     *
     * @param  bool  $withYesNo  also fields «Yes/No»: they answer a question but have no place in a name
     * @return array<string, FieldDefinition> by code
     */
    public function fields(?Workspace $workspace, bool $withYesNo = false): array
    {
        return FieldDefinition::query()
            ->where(static fn ($query) => $query->whereNull('workspace_id')
                ->when($workspace !== null, static fn ($query) => $query->orWhere('workspace_id', $workspace->id)))
            ->where('status', AttributeStatus::Active)
            ->whereIn('data_type', $withYesNo ? [...self::FIELD_TYPES, AttributeDataType::Boolean] : self::FIELD_TYPES)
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
            ->get(['id', 'workspace_id', 'name', 'sku', 'brand_id', 'barcode_ean', 'name_translations', 'product_type_id', 'product_type_source', 'category_id']);
        $keys = $products->modelKeys();
        $models = $this->models($keys);
        $colors = $this->colors($keys, $this->locales->primary($workspace));
        $choices = $this->choices($keys);
        $chosen = $choices->flatten(1)->filter(static fn (FieldBinding $binding): bool => $binding->fieldDefinition->code !== 'color');
        [$fields, $variantFields] = $this->fieldValues(
            $keys,
            [...array_intersect_key($this->fields($workspace, withYesNo: true), array_flip($codes)), ...$chosen->pluck('fieldDefinition')->keyBy('code')->all()],
            $chosen->pluck('id')->unique()->values()->all(),
        );
        $variants = ProductVariant::query()->whereIn('product_id', $keys)->orderBy('id')->get(['id', 'product_id', 'sku', 'barcode_ean'])->groupBy('product_id');
        // What belongs to other types only, «ISOFIX» of a stroller, is no fact about this product, except a declared choice.
        $foreign = $this->foreignCodes($workspace, $products->pluck('product_type_id', 'id')->filter()->map(strval(...))->all());
        foreach ($products as $product) {
            $codes = array_diff_key($foreign[$product->product_type_id] ?? [], $choices->get($product->id, collect())->keyBy('fieldDefinition.code')->all());
            if ($codes === []) {
                continue;
            }
            $fields[$product->id] = array_diff_key($fields[$product->id] ?? [], $codes);
            foreach ($variants->get($product->id, []) as $variant) {
                $variantFields[$variant->id] = array_diff_key($variantFields[$variant->id] ?? [], $codes);
            }
        }
        $sources = $this->sources($keys);
        $types = $this->confirmedTypes($products);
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
                types: $types[$product->id]['types'] ?? [],
                titles: $types[$product->id]['titles'] ?? [],
            ),
            $variants->get($product->id, collect()),
            $variantFields,
            $colors,
            $choices->get($product->id, collect())->pluck('fieldDefinition.code')->all(),
        ))->values()->all();
    }

    /**
     * The one way to compose names of products of a shop: a screen, a preparation and the grouping get the same answer.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<NameProduct>  $products
     */
    public function composer(Workspace $workspace, array $settings, array $products): NameComposer
    {
        $brands = $this->brands($workspace);

        return new NameComposer($settings, $brands, $this->neighbours($workspace, $products, new NameParser($settings, $brands)));
    }

    /**
     * All products of the brands of these products, and those without a brand, whose names show where a model ends. A brand may
     * be known from the name only. Only what is needed to read a name.
     *
     * @param  list<NameProduct>  $products
     * @return list<NameProduct> newest first
     */
    public function neighbours(Workspace $workspace, array $products, NameParser $parser): array
    {
        $names = array_map(static fn (NameProduct $product): ?string => filled($product->brand) ? $product->brand : $parser->parse((string) $product->original(), $product)->brand, $products);
        $brands = Brand::query()->where('workspace_id', $workspace->id)->whereIn('name', array_values(array_unique(array_filter($names))))->pluck('id')->all();
        $products = Product::query()
            ->where('workspace_id', $workspace->id)
            ->where(static fn ($query) => $query->whereIn('brand_id', $brands)->orWhereNull('brand_id'))
            ->with('brand:id,name')
            ->latest('id')
            ->select(['id', 'workspace_id', 'name', 'sku', 'brand_id', 'barcode_ean', 'product_type_id', 'product_type_source', 'category_id'])
            ->groupLimit(self::NEIGHBOURS, 'brand_id')
            ->get()->sortByDesc('id')->values();
        $keys = $products->modelKeys();
        $models = $this->models($keys);
        $sources = $this->sources($keys);
        $types = $this->confirmedTypes($products);

        return $products->map(static fn (Product $product): NameProduct => new NameProduct(
            key: (string) $product->id,
            name: (string) $product->name,
            brand: $product->brand?->name,
            model: $models->get($product->id),
            sku: $product->sku,
            codes: array_values(array_filter([$product->barcode_ean, ...($sources[$product->id]['codes'] ?? [])], filled(...))),
            source: $sources[$product->id]['name'] ?? null,
            types: $types[$product->id]['types'] ?? [],
            titles: $types[$product->id]['titles'] ?? [],
        ))->values()->all();
    }

    /**
     * What is known about the type of goods besides the supplier name: the type a person has chosen, and titles of pages already read on
     * confirmed addresses of the manufacturer about exactly this product. A category is not used: it holds different goods.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array{types: list<string>, titles: list<string>}> by product
     */
    private function confirmedTypes(Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }
        $types = ProductType::query()->whereKey($products->pluck('product_type_id')->filter()->unique()->all())->where('is_default', false)->get(['id', 'localized_labels'])->keyBy('id');
        $pages = ProductCharacteristicPage::query()->whereIn('product_id', $products->modelKeys())->where('role', PageRole::Same)->get(['product_id', 'url', 'name'])->groupBy('product_id');
        $sites = BrandSiteRules::load((string) $products->first()->workspace_id, $products->whereIn('id', $pages->keys())->pluck('brand_id')->filter()->map(strval(...))->values()->all());
        $result = [];
        foreach ($products as $product) {
            $titles = $product->brand_id === null ? [] : $pages->get($product->id, collect())->filter(static function (ProductCharacteristicPage $page) use ($sites, $product): bool {
                $address = BrandAddress::parse($page->url);

                return $address !== null && $sites->isFactPage((string) $product->brand_id, $product->category_id === null ? null : (int) $product->category_id, $address);
            })->pluck('name')->all();
            $result[$product->id] = ['types' => $product->product_type_source === ProductTypeByCategory::BY_PERSON ? array_values(array_filter((array) $types->get($product->product_type_id)?->localized_labels, is_string(...))) : [], 'titles' => $titles];
        }

        return $result;
    }

    /**
     * @param  list<int>  $products
     * @return Collection<int, mixed> by product
     */
    private function models(array $products): Collection
    {
        return $this->values('model', static fn (array $bindings): Collection => ProductFieldValue::query()
            ->whereIn('field_binding_id', $bindings)->whereIn('product_id', $products)->pluck('value_text', 'product_id'));
    }

    /**
     * Codes of fields that belong to other product types only.
     *
     * @param  array<int, string>  $types  by product
     * @return array<string, array<string, true>> by type
     */
    public function foreignCodes(Workspace $workspace, array $types): array
    {
        $foreign = $this->foreign->of((string) $workspace->id, array_values(array_unique($types)));
        $codes = FieldDefinition::withoutWorkspaceScope()->whereKey(array_keys(array_replace([], ...array_values($foreign))))->pluck('code', 'id')->all();

        return array_map(static fn (array $ids): array => array_fill_keys(array_intersect_key($codes, $ids), true), $foreign);
    }

    /**
     * Only a declared choice (`ProductVariantAxis`) tells variants apart: it leaves the common name and goes to the names
     * of the variants. Any other value that differs, or that some variants lack, stays out of both and is reported.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @param  array<int, array<string, NameField>>  $fields  by variant
     * @param  array<int, string>  $colors  by variant
     * @param  list<string>  $choices  codes of the declared choices
     */
    private static function withVariants(NameProduct $product, Collection $variants, array $fields, array $colors, array $choices): NameProduct
    {
        $colors = array_intersect_key($colors, $variants->keyBy('id')->all());
        $common = $product->fields;
        $own = $axes = $differing = [];
        $texts = ['color' => $colors];
        foreach ($variants as $variant) {
            foreach ($fields[$variant->id] ?? [] as $code => $field) {
                $own[$code][$variant->id] = $field;
            }
        }
        foreach ($own as $code => $values) {
            // A value of the whole product holds for a variant without its own.
            $own[$code] = isset($common[$code]) ? $values + array_fill_keys($variants->modelKeys(), $common[$code]) : $values;
            $texts[$code] = array_map(static fn (NameField $field): string => $field->text, $own[$code]);
        }
        foreach ([...$texts, ...array_diff_key(array_fill_keys($choices, []), $texts)] as $code => $values) {
            $distinct = array_values(array_unique($values));
            if (in_array($code, $choices, true)) {
                $axes[$code] = $distinct;
            } elseif (count($distinct) > 1 || ($values !== [] && count($values) < $variants->count())) {
                $differing[$code] = $distinct;
            } elseif (isset($own[$code])) {
                $common[$code] = reset($own[$code]);
            }
        }
        $common = array_diff_key($common, $axes, $differing);
        $names = $axes === [] || $product->original() === null ? [] : $variants->map(static fn (ProductVariant $variant): NameProduct => new NameProduct(...[
            ...get_object_vars($product),
            'key' => (string) $variant->id,
            'sku' => $variant->sku,
            'codes' => array_values(array_filter([...$product->codes, $product->sku, $variant->barcode_ean], filled(...))),
            'colors' => isset($colors[$variant->id]) && ! isset($differing['color']) ? [$colors[$variant->id]] : [],
            // A stored name belongs to the product.
            'values' => [],
            'source' => $product->original(),
            'fields' => [...$common, ...array_filter(array_map(static fn (array $values): ?NameField => $values[$variant->id] ?? null, array_intersect_key($own, $axes)))],
            'axes' => $axes,
            'differing' => $differing,
            'isVariant' => true,
        ]))->values()->all();

        return new NameProduct(...[
            ...get_object_vars($product),
            'colors' => array_values(array_unique($colors)),
            'fields' => $common,
            'axes' => $axes,
            'differing' => $differing,
            'variants' => $names,
        ]);
    }

    /**
     * @param  list<int>  $products
     * @return Collection<int, Collection<int, FieldBinding>> declared choices by product
     */
    private function choices(array $products): Collection
    {
        return ProductVariantAxis::query()->whereIn('product_id', $products)->with('fieldBinding.fieldDefinition')->orderBy('sort_order')->get()
            ->groupBy('product_id')
            ->map(static fn (Collection $axes): Collection => $axes->pluck('fieldBinding')->filter()->values());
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
     * @param  list<string>  $chosen  bindings of declared choices: buyers see them whatever the field says
     * @return array{0: array<int, array<string, NameField>>, 1: array<int, array<string, NameField>>} by product, by variant
     */
    private function fieldValues(array $products, array $definitions, array $chosen): array
    {
        if ($definitions === []) {
            return [[], []];
        }
        $byId = array_column($definitions, null, 'id');
        $bindings = FieldBinding::query()->whereIn('field_definition_id', array_keys($byId))
            ->where(static fn (Builder $query) => $query->where(self::allowed(...))->orWhereIn('id', $chosen))->pluck('field_definition_id', 'id');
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
        if ($definition->data_type === AttributeDataType::Boolean) {
            $words = is_numeric($number) ? array_filter(array_map(
                static fn (string $locale): ?string => Lang::hasForLocale('buyer_voice.yes', $locale) ? __((float) $number === 0.0 ? 'buyer_voice.no' : 'buyer_voice.yes', locale: $locale) : null,
                array_combine($languages, $languages),
            )) : [];

            return $words === [] ? null : new NameField($words[$languages[0]] ?? reset($words), $words);
        }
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
        return Brand::query()->where('workspace_id', $workspace->id)->where('is_active', true)->pluck('name')->all();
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
