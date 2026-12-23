<?php

namespace App\Services\Ai\Names;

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
use Illuminate\Support\Collection;

/** Products of a workspace as the name process sees them. Reads only. */
final class NameCatalog
{
    public function __construct(
        private readonly ContentLocaleResolver $locales,
        private readonly FieldDefinitionOptionCatalog $options,
        private readonly TranslationStateResolver $states,
    ) {}

    /**
     * @param  list<int>|null  $ids
     * @return list<NameProduct> newest first
     */
    public function products(Workspace $workspace, int $limit, ?array $ids = null): array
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
        $sources = $this->sources($keys);
        $locales = $this->locales->enabled($workspace);
        $provenance = ProductLocalizedValueProvenance::query()
            ->whereIn('product_id', $keys)
            ->where('field', LocalizedProductField::Name)
            ->get(['product_id', 'locale', 'origin', 'source_locale', 'source_hash'])
            ->groupBy('product_id');

        return $products->map(fn (Product $product): NameProduct => new NameProduct(
            key: (string) $product->id,
            name: (string) $product->name,
            brand: $product->brand?->name,
            model: $models->get($product->id),
            colors: $colors[$product->id] ?? [],
            sku: $product->sku,
            codes: array_values(array_filter([$product->barcode_ean, ...($sources[$product->id]['codes'] ?? [])], filled(...))),
            source: $sources[$product->id]['name'] ?? null,
            values: $this->storedNames($product, $locales, $provenance->get($product->id, collect())->keyBy('locale')),
        ))->values()->all();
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
     * @return array<int, list<string>>
     */
    private function colors(array $products, string $locale): array
    {
        $definition = FieldDefinition::query()->where('code', 'color')->first();
        $codes = $this->values('color', static fn (array $bindings): Collection => VariantFieldValue::query()
            ->whereIn('field_binding_id', $bindings)
            ->whereIn('variant_id', ProductVariant::query()->select('id')->whereIn('product_id', $products))
            ->with('variant:id,product_id')
            ->get()
            ->groupBy('variant.product_id')
            ->map(static fn (Collection $values): array => $values->pluck('value_text')->filter()->unique()->values()->all()));

        return $codes->map(fn (array $values): array => array_map(
            fn (string $code): string => $definition === null ? $code : $this->options->localizedOptionLabel($definition, $code, $locale),
            $values,
        ))->all();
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
