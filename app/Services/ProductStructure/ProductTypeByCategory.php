<?php

namespace App\Services\ProductStructure;

use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductTypeAttributeSetDefault;
use App\Models\Category;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\ProductActiveOptionalGroup;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariantAxis;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The type of a product follows its category (ADR-116). A person has linked the category to an attribute set of a store, and the
 * set to a type. Only a category that leads to exactly one type decides, and only for a product whose name does not speak against
 * the category (`CategoryByName`); what a person has chosen is never changed.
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
        // A set that has left the store decides nothing, whichever way it is linked to a type.
        $sets = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)->whereKey($sets)->whereNull('missing_since')->pluck('id');
        if ($sets->isEmpty()) {
            return [];
        }

        $types = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)->whereKey($sets)->whereNotNull('product_type_id')->pluck('product_type_id')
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

    /** The type of one product, null when its category decides nothing or its name does not confirm the category. */
    public function typeFor(Product $product): ?string
    {
        $workspaceId = (string) $product->workspace_id;
        $type = $this->resolve($workspaceId, $product->category_id === null ? null : (int) $product->category_id);

        return $type !== null && CategoryByName::in($workspaceId)->unconfirmed(collect([$product]), (int) $product->category_id) === [] ? $type : null;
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

        $target = $this->typeFor($product);
        $type = $target ?? (string) $default;
        if ($type !== (string) $stored->product_type_id) {
            if ($this->wouldLoseChoices([(int) $product->id], $type) !== []) {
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
     * @param  list<int|null>|null  $categoryIds  all categories when null; null in the list means products without a category
     * @return array{assigned: int, taken_back: int, no_category: int, no_type: int, several_types: int, not_confirmed: int, declared_choices: int}
     */
    public function assign(string $workspaceId, ?array $categoryIds = null, bool $write = true): array
    {
        $result = ['assigned' => 0, 'taken_back' => 0, 'no_category' => 0, 'no_type' => 0, 'several_types' => 0, 'not_confirmed' => 0, 'declared_choices' => 0];
        $default = ProductType::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('is_default', true)->value('id');
        if ($default === null || ! $this->available()) {
            return $result;
        }

        $names = CategoryByName::in($workspaceId);
        $waiting = static fn () => Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->when($categoryIds !== null, static fn ($query) => $query->where(static fn ($query) => $query->whereIn('category_id', array_filter($categoryIds, is_int(...)))
                ->when(in_array(null, $categoryIds, true), static fn ($query) => $query->orWhereNull('category_id'))))
            ->where(static fn ($query) => $query->where('product_type_source', self::BY_CATEGORY)
                ->orWhere(static fn ($query) => $query->whereNull('product_type_source')->where('product_type_id', $default)));
        foreach ($waiting()->distinct()->pluck('category_id') as $categoryId) {
            $candidates = $categoryId === null ? [] : $this->candidates($workspaceId, (int) $categoryId);
            if (count($candidates) !== 1) {
                $result[$categoryId === null ? 'no_category' : ($candidates === [] ? 'no_type' : 'several_types')] += $waiting()->where('category_id', $categoryId)->count();
            }

            $type = count($candidates) === 1 ? $candidates[0] : null;
            $ids = $waiting()->where('category_id', $categoryId)
                ->when($type === null, static fn ($query) => $query->where('product_type_id', '!=', $default))->pluck('id')->map(intval(...));
            foreach ($ids->chunk(self::CHUNK) as $chunk) {
                $products = Product::withoutWorkspaceScope()->whereKey($chunk->all())->get([...CategoryByName::COLUMNS, 'product_type_id']);
                $doubtful = $type === null ? $products->modelKeys() : array_keys($names->unconfirmed($products, (int) $categoryId));
                $result['not_confirmed'] += $type === null ? 0 : count($doubtful);
                foreach ([['assigned', $type, self::BY_CATEGORY, $products->except($doubtful)], ['taken_back', (string) $default, null, $products->only($doubtful)]] as [$counter, $target, $source, $group]) {
                    $changed = $group->where('product_type_id', '!=', $target)->modelKeys();
                    if ($changed !== []) {
                        [$count, $blocked] = $this->move(static fn () => $waiting()->where('category_id', $categoryId), $changed, $target, $source, $write);
                        $result[$counter] += $count;
                        $result['declared_choices'] += $blocked;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Products that wait for a type because their name does not confirm the category.
     *
     * @return list<array{id: int, sku: string, name: string, category: string, by_name: string}>
     */
    public function notConfirmed(string $workspaceId): array
    {
        $names = CategoryByName::in($workspaceId);
        $categories = Category::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->pluck('name', 'id');
        $result = [];
        foreach ($categories as $categoryId => $category) {
            if ($this->resolve($workspaceId, (int) $categoryId) === null) {
                continue;
            }
            Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('category_id', $categoryId)
                ->where(static fn ($query) => $query->whereNull('product_type_source')->orWhere('product_type_source', self::BY_CATEGORY))
                ->select(CategoryByName::COLUMNS)
                ->chunkById(self::CHUNK, static function ($products) use ($names, $categories, $categoryId, $category, &$result): void {
                    foreach ($names->unconfirmed($products, (int) $categoryId) as $id => $found) {
                        $product = $products->find($id);
                        $result[] = ['id' => $id, 'sku' => (string) $product->sku, 'name' => (string) $product->name,
                            'category' => (string) $category, 'by_name' => $found === null ? '' : (string) $categories[$found]];
                    }
                });
        }

        return $result;
    }

    /**
     * @param  \Closure(): Builder<Product>  $waiting
     * @param  list<int>  $ids
     * @return array{0: int, 1: int} moved, and kept because of the declared choices of a buyer
     */
    private function move(\Closure $waiting, array $ids, string $type, ?string $source, bool $write): array
    {
        $blocked = $this->wouldLoseChoices($ids, $type);
        $free = array_values(array_diff($ids, $blocked));

        return [! $write || $free === [] ? count($free) : DB::transaction(function () use ($waiting, $free, $type, $source): int {
            // Somebody may have chosen a type or moved the product since it was read.
            $locked = $waiting()->whereKey($free)->orderBy('id')->lockForUpdate()->pluck('id')->map(intval(...))->all();
            $this->forgetGroups($locked, $type);

            return Product::withoutWorkspaceScope()->whereKey($locked)->update(['product_type_id' => $type, 'product_type_source' => $source]);
        }), count($blocked)];
    }

    /**
     * Types from before this rule, or chosen by a person, that differ from what the category says now. They are only shown: whether
     * such a type is a mistake a person decides.
     *
     * @return list<array{id: int, sku: string, name: string, category: string, now: string, by_category: string}>
     */
    public function differing(string $workspaceId): array
    {
        $types = ProductType::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->get()->keyBy('id');
        $label = static fn (ProductType $type): string => (string) ($type->localized_labels[app()->getLocale()] ?? $type->code);
        $byCategory = [];
        $result = [];
        $products = Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereIn('product_type_id', $types->where('is_default', false)->keys())
            ->where(static fn ($query) => $query->whereNull('product_type_source')->orWhere('product_type_source', self::BY_PERSON))
            ->with(['category' => static fn ($query) => $query->withoutGlobalScopes()])->orderBy('id');
        foreach ($products->lazy(self::CHUNK) as $product) {
            $category = $product->category_id === null ? null : (int) $product->category_id;
            $target = $byCategory[$category ?? 0] ??= $this->resolve($workspaceId, $category) ?? '';
            if ($target !== (string) $product->product_type_id) {
                $result[] = ['id' => (int) $product->id, 'sku' => (string) $product->sku, 'name' => (string) $product->name, 'category' => (string) $product->category?->name,
                    'now' => $label($types[$product->product_type_id]), 'by_category' => $target === '' ? '' : $label($types[$target])];
            }
        }

        return $result;
    }

    /**
     * A person has looked at the list and wants these products to follow their category from now on.
     *
     * @param  list<int>  $productIds
     * @return array{following: int, declared_choices: int} the second kept their type for now
     */
    public function letFollow(string $workspaceId, array $productIds): array
    {
        return DB::transaction(function () use ($workspaceId, $productIds): array {
            $products = Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
                ->whereKey($productIds)->orderBy('id')->lockForUpdate()->get(['id', 'category_id']);
            Product::withoutWorkspaceScope()->whereKey($products->modelKeys())->update(['product_type_source' => self::BY_CATEGORY]);
            $result = $this->assign($workspaceId, $products->pluck('category_id')->unique()->map(static fn ($id): ?int => $id === null ? null : (int) $id)->values()->all());

            return ['following' => $products->count(), 'declared_choices' => $result['declared_choices']];
        });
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
     * Products whose declared choices of a buyer stand on fields the other type does not have.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    private function wouldLoseChoices(array $productIds, string $typeId): array
    {
        $groups = ProductTypeGroupPlacement::withoutWorkspaceScope()->select('id')->where('product_type_id', $typeId)
            ->where(static fn ($query) => $query->where('is_optional', false)->orWhere('default_active', true));

        return ProductVariantAxis::withoutWorkspaceScope()->whereIn('product_id', $productIds)
            ->whereNotIn('field_binding_id', ProductTypeFieldPlacement::withoutWorkspaceScope()->select('field_binding_id')
                ->where('product_type_id', $typeId)->whereIn('product_type_group_placement_id', $groups))
            ->distinct()->pluck('product_id')->map(intval(...))->all();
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
