<?php

namespace App\Services\Ai\Names;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\Brand;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Sync\FieldDefinitionOptionCatalog;
use Illuminate\Support\Collection;

/** Products of a workspace as the name process sees them. Reads only. */
final class NameCatalog
{
    public function __construct(
        private readonly ContentLocaleResolver $locales,
        private readonly FieldDefinitionOptionCatalog $options,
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
            ->get(['id', 'workspace_id', 'name', 'sku', 'brand_id']);
        $keys = $products->modelKeys();
        $models = $this->values('model', static fn (array $bindings): Collection => ProductFieldValue::query()
            ->whereIn('field_binding_id', $bindings)->whereIn('product_id', $keys)->pluck('value_text', 'product_id'));
        $colors = $this->colors($keys, $this->locales->primary($workspace));
        $manual = ProductLocalizedValueProvenance::query()
            ->whereIn('product_id', $keys)
            ->where('field', LocalizedProductField::Name)
            ->where('locale', $this->locales->primary($workspace))
            ->where('origin', LocalizedValueOrigin::Manual)
            ->pluck('product_id')->flip();

        return $products->map(static fn (Product $product): NameProduct => new NameProduct(
            key: (string) $product->id,
            name: (string) $product->name,
            brand: $product->brand?->name,
            model: $models->get($product->id),
            colors: $colors[$product->id] ?? [],
            sku: $product->sku,
            isManual: $manual->has($product->id),
        ))->values()->all();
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
