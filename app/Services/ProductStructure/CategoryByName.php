<?php

namespace App\Services\ProductStructure;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\Workspace;
use App\Services\Ai\Names\NameFacts;
use App\Services\Ai\Names\NameParser;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use Illuminate\Support\Collection;

/**
 * The category a product belongs to by what the shop knows about it. The names dictionary links a type of goods to a category
 * (ADR-105); a brand may have a category for products whose name states no type. A category with such links is believed only when
 * the product confirms it; a category nobody has linked is believed unless the product speaks for another one. A shop without
 * links decides by the category alone, and the word of a person (`category_confirmed`) is above all of this.
 */
final class CategoryByName
{
    public const array COLUMNS = ['id', 'name', 'sku', 'brand_id', 'category_id', 'category_confirmed', 'category_version'];

    /** @var array<int, int|null> category => parent */
    private array $parents = [];

    /** @var array<int, true> categories a type of goods or a brand is linked to */
    private array $linked = [];

    /** @var array<string, array{name: string, active: bool, category: int|null}> by id */
    private array $brands = [];

    private ?NameParser $parser = null;

    /** @param array<string, mixed> $settings of names */
    private function __construct(private readonly string $workspaceId, private readonly array $settings)
    {
        $this->parents = Category::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->pluck('parent_id', 'id')
            ->map(static fn ($parent): ?int => $parent === null ? null : (int) $parent)->all();
        foreach (Brand::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->get(['id', 'name', 'is_active', 'category_id']) as $brand) {
            $this->brands[(string) $brand->id] = ['name' => (string) $brand->name, 'active' => (bool) $brand->is_active, 'category' => $brand->category_id === null ? null : (int) $brand->category_id];
        }
        $links = array_filter([...array_column($settings['types'], 'category'), ...array_column($this->brands, 'category')]);
        $this->linked = array_intersect_key(array_fill_keys($links, true), $this->parents);
    }

    public static function in(string $workspaceId): self
    {
        return new self($workspaceId, NameSettings::normalize(ProcessVersions::of(NameSettings::class)->settings(Workspace::query()->find($workspaceId))));
    }

    /**
     * What a parsed name says. A type without a category is a question to a person: the brand must not hide it.
     *
     * @param  string|null  $brandId  the brand of the card, else the one the name states
     */
    public function categoryOf(string $name, NameFacts $facts, ?string $brandId): ?int
    {
        $type = $this->typeOf($name, $facts);
        $category = $type === null ? ($this->brands[$this->brandOf($facts, $brandId) ?? '']['category'] ?? null) : ($type['category'] ?? null);

        return isset($this->linked[$category ?? 0]) ? (int) $category : null;
    }

    /**
     * The rule behind `categoryOf()`, for the history of decisions.
     *
     * @return array{key: string, basis: array<string, mixed>}|null
     */
    public function ground(string $name, NameFacts $facts, ?string $brandId): ?array
    {
        if ($this->categoryOf($name, $facts, $brandId) === null) {
            return null;
        }
        $type = $this->typeOf($name, $facts);
        $brand = (string) $this->brandOf($facts, $brandId);

        return $type !== null ? ['key' => 'type:'.$type['id'], 'basis' => $type]
            : ['key' => 'brand:'.$brand, 'basis' => array_diff_key($this->brands[$brand], ['active' => true])];
    }

    /** @return array<string, mixed>|null row of the dictionary */
    private function typeOf(string $name, NameFacts $facts): ?array
    {
        return $facts->type ?? $this->parser()->typeInside($name);
    }

    private function parser(): NameParser
    {
        return $this->parser ??= new NameParser($this->settings, array_column(array_filter($this->brands, static fn (array $brand): bool => $brand['active']), 'name'));
    }

    private function brandOf(NameFacts $facts, ?string $brandId): ?string
    {
        $found = $brandId ?? array_find_key($this->brands, static fn (array $brand): bool => $brand['active'] && $brand['name'] === $facts->brand);

        return $found === null ? null : (string) $found;
    }

    /**
     * @param  Collection<int, Product>  $products  with COLUMNS
     * @return array<int, array{name: string, type: array<string, mixed>|null, brand: string|null, category: int|null, ground: array{key: string, basis: array<string, mixed>}|null}> by product; the name is the one of the supplier
     */
    public function read(Collection $products): array
    {
        $sources = $this->sourceNames($products->pluck('id')->filter()->map(intval(...))->all());
        $result = [];
        foreach ($products as $product) {
            $name = $sources[(int) $product->id] ?? (string) $product->name;
            $brandId = $product->brand_id === null ? null : (string) $product->brand_id;
            $facts = $this->parser()->parse($name, new NameProduct((string) $product->id, $name, $this->brands[$brandId ?? '']['name'] ?? null, sku: $product->sku));
            $result[(int) $product->id] = ['name' => $name, 'type' => $this->typeOf($name, $facts), 'brand' => $this->brandOf($facts, $brandId), 'category' => $this->categoryOf($name, $facts, $brandId),
                'ground' => $this->ground($name, $facts, $brandId)];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Product>  $products  of one category, with COLUMNS
     * @return array<int, int|null> products that do not confirm it => the category they speak for, null when it is not known
     */
    public function unconfirmed(Collection $products, int $categoryId): array
    {
        $products = $products->reject(static fn (Product $product): bool => (bool) $product->category_confirmed);
        if ($this->linked === [] || $products->isEmpty()) {
            return [];
        }

        return array_filter(array_map(static fn (array $row): ?int => $row['category'], $this->read($products)), fn (?int $found): bool => ! $this->agrees($categoryId, $found));
    }

    /** A subcategory without links of its own is described by the nearest category above it. */
    public function agrees(int $categoryId, ?int $found): bool
    {
        $seen = [];
        for ($id = $categoryId; $id !== null && ! isset($seen[$id]); $id = $this->parents[$id] ?? null) {
            if (isset($this->linked[$id])) {
                return $id === $found;
            }
            $seen[$id] = true;
        }

        return $found === null;
    }

    /**
     * The name of the supplier: the current one may have been written by the platform.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function sourceNames(array $ids): array
    {
        $result = [];
        $records = $ids === [] ? [] : SourceRecord::withoutWorkspaceScope()->where('workspace_id', $this->workspaceId)
            ->whereIn('product_id', $ids)->whereNull('parent_external_id')
            ->orderBy('first_seen_at')->orderBy('id')->get(['id', 'product_id', 'source_snapshot']);
        foreach ($records as $record) {
            $name = ((array) $record->source_snapshot)['origin_supplier_name'] ?? null;
            if (is_string($name) && filled($name)) {
                $result[(int) $record->product_id] ??= $name;
            }
        }

        return $result;
    }
}
