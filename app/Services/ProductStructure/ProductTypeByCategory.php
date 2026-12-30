<?php

namespace App\Services\ProductStructure;

use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductTypeAttributeSetDefault;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\ProductActiveOptionalGroup;
use App\Models\ProductType;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariantAxis;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The type of a product follows its category (ADR-116). A person has linked the category to an attribute set of a store, and the
 * set to a type. Only a category that leads to exactly one type decides; what a person has chosen is never changed.
 */
final class ProductTypeByCategory
{
    public const string BY_CATEGORY = 'category';

    public const string BY_PERSON = 'manual';

    private const int CHUNK = 500;

    public static function codeForSet(string $name, string $providerSetId): string
    {
        $slug = Str::slug($name, '_');

        return 'mg_type_'.($slug !== '' ? $slug : 'set_'.$providerSetId);
    }

    public function available(): bool
    {
        return Schema::hasColumn('products', 'product_type_source');
    }

    /** @return list<string> types the category may mean: one is an answer, none or several are a question to a person */
    public function candidates(string $workspaceId, int $categoryId): array
    {
        $sets = ConnectorCategoryMapping::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('category_id', $categoryId)
            ->whereNotNull('adobe_product_attribute_set_id')
            ->pluck('adobe_product_attribute_set_id');
        if ($sets->isEmpty()) {
            return [];
        }

        $types = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)->whereKey($sets)->whereNull('missing_since')->whereNotNull('product_type_id')->pluck('product_type_id')
            // Several types of the shop may share one set of the store.
            ->merge(AdobeProductTypeAttributeSetDefault::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)->whereIn('adobe_product_attribute_set_id', $sets)->pluck('product_type_id'))
            ->unique();

        return ProductType::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)->whereKey($types)->where('status', 'active')->where('is_default', false)
            ->orderBy('id')->pluck('id')->map(strval(...))->all();
    }

    public function resolve(string $workspaceId, ?int $categoryId): ?string
    {
        $candidates = $categoryId === null ? [] : $this->candidates($workspaceId, $categoryId);

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /** Called before a product with another category is saved. */
    public function follow(Product $product): void
    {
        $workspaceId = (string) $product->workspace_id;
        $default = ProductType::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('is_default', true)->value('id');
        // Read again: the model may be old or loaded without these columns, and a person's choice must not be lost.
        $stored = Product::withoutWorkspaceScope()->whereKey($product->id)->toBase()->first(['product_type_id', 'product_type_source']);
        $isOurs = $stored?->product_type_source === self::BY_CATEGORY
            || ($stored !== null && $stored->product_type_source === null && (string) $stored->product_type_id === (string) $default);
        if (! $isOurs || $default === null) {
            return;
        }

        $target = $this->resolve($workspaceId, $product->category_id === null ? null : (int) $product->category_id);
        $type = $target ?? (string) $default;
        if ($type !== (string) $stored->product_type_id) {
            if ($this->withAxes([(int) $product->id]) !== []) {
                return;
            }
            $this->forgetGroups([(int) $product->id], $type);
        }
        $product->setAttribute('product_type_id', $type);
        $product->setAttribute('product_type_source', $target === null ? null : self::BY_CATEGORY);
    }

    /**
     * Gives their type to products that wait for it, after the links of a category or a set changed. A type the category no longer
     * decides is taken back, as a new product of this category would not get it either.
     *
     * @param  list<int>|null  $categoryIds  all categories when null
     * @return array{assigned: int, taken_back: int, no_category: int, no_type: int, several_types: int, declared_choices: int}
     */
    public function assign(string $workspaceId, ?array $categoryIds = null, bool $write = true): array
    {
        $result = ['assigned' => 0, 'taken_back' => 0, 'no_category' => 0, 'no_type' => 0, 'several_types' => 0, 'declared_choices' => 0];
        $default = ProductType::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('is_default', true)->value('id');
        if ($default === null || ! $this->available()) {
            return $result;
        }

        $waiting = static fn () => Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->when($categoryIds !== null, static fn ($query) => $query->whereIn('category_id', $categoryIds))
            ->where(static fn ($query) => $query->where('product_type_source', self::BY_CATEGORY)
                ->orWhere(static fn ($query) => $query->whereNull('product_type_source')->where('product_type_id', $default)));
        $result['no_category'] = $waiting()->whereNull('category_id')->count();

        foreach ($waiting()->whereNotNull('category_id')->distinct()->pluck('category_id') as $categoryId) {
            $candidates = $this->candidates($workspaceId, (int) $categoryId);
            if (count($candidates) !== 1) {
                $result[$candidates === [] ? 'no_type' : 'several_types'] += $waiting()->where('category_id', $categoryId)->count();
            }

            $type = count($candidates) === 1 ? $candidates[0] : (string) $default;
            [$counter, $source] = count($candidates) === 1 ? ['assigned', self::BY_CATEGORY] : ['taken_back', null];
            $ids = $waiting()->where('category_id', $categoryId)->where('product_type_id', '!=', $type)->pluck('id')->map(intval(...));
            foreach ($ids->chunk(self::CHUNK) as $chunk) {
                $blocked = $this->withAxes($chunk->values()->all());
                $free = array_values(array_diff($chunk->all(), $blocked));
                $result['declared_choices'] += count($blocked);
                $result[$counter] += ! $write ? count($free) : DB::transaction(function () use ($waiting, $free, $categoryId, $type, $source): int {
                    // Somebody may have chosen a type or moved the product since it was read.
                    $locked = $waiting()->where('category_id', $categoryId)->whereKey($free)->orderBy('id')->lockForUpdate()->pluck('id')->map(intval(...))->all();
                    $this->forgetGroups($locked, $type);

                    return Product::withoutWorkspaceScope()->whereKey($locked)
                        ->update(['product_type_id' => $type, 'product_type_source' => $source]);
                });
            }
        }

        return $result;
    }

    /** @param list<string> $setIds */
    public function assignForSets(string $workspaceId, array $setIds): void
    {
        $categories = ConnectorCategoryMapping::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereIn('adobe_product_attribute_set_id', $setIds)->pluck('category_id')->map(intval(...))->unique()->values()->all();
        if ($categories !== []) {
            $this->assign($workspaceId, $categories);
        }
    }

    /**
     * The choices of a buyer are declared on fields of the present type, so only a person may change it.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    private function withAxes(array $productIds): array
    {
        return ProductVariantAxis::withoutWorkspaceScope()->whereIn('product_id', $productIds)->distinct()->pluck('product_id')->map(intval(...))->all();
    }

    /**
     * Switched groups of the former type mean nothing in the new one. Values of fields are never deleted.
     *
     * @param  list<int>  $productIds
     */
    private function forgetGroups(array $productIds, string $typeId): void
    {
        ProductActiveOptionalGroup::withoutWorkspaceScope()->whereIn('product_id', $productIds)
            ->whereNotIn('product_type_group_placement_id', ProductTypeGroupPlacement::withoutWorkspaceScope()->select('id')->where('product_type_id', $typeId))
            ->delete();
    }
}
