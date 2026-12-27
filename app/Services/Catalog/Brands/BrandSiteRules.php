<?php

namespace App\Services\Catalog\Brands;

use App\Enums\BrandSourceState;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\Category;
use Illuminate\Support\Collection;

/**
 * Which address of a brand serves a product. The address of its category goes first, then that of the nearest category above,
 * then the common one. Loaded once for many products.
 */
final readonly class BrandSiteRules
{
    /**
     * @param  Collection<string, Collection<int, BrandSource>>  $sources  by brand
     * @param  array<int, ?int>  $parents  category => the one above
     */
    private function __construct(private Collection $sources, private array $parents) {}

    /** @param list<string> $brandIds */
    public static function load(string $workspaceId, array $brandIds): self
    {
        $sources = $brandIds === [] ? collect() : BrandSource::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('brand_id', array_unique($brandIds))
            ->with(['categories' => static fn ($query) => $query->withoutGlobalScopes()->select('categories.id', 'categories.name', 'categories.localized_names')])
            ->orderByRaw("case reason when 'official_site' then 0 when 'person' then 1 else 2 end")->orderBy('host')->orderBy('path')->get();
        $needsTree = $sources->contains(static fn (BrandSource $source): bool => ! $source->for_all_categories);

        return new self(
            $sources->groupBy(static fn (BrandSource $source): string => (string) $source->brand_id),
            $needsTree ? Category::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->pluck('parent_id', 'id')
                ->map(static fn (mixed $parent): ?int => $parent === null ? null : (int) $parent)->all() : [],
        );
    }

    /** @return list<BrandSource> where characteristics of a product may be taken from */
    public function facts(string $brandId, ?int $categoryId): array
    {
        $usable = $this->confirmed($brandId)->filter(static fn (BrandSource $source): bool => $source->takes_facts);

        return $this->nearest($usable, $categoryId)['sources'] ?: $usable->filter(static fn (BrandSource $source): bool => $source->for_all_categories)->values()->all();
    }

    /** True only for a page of an address in use. A name inside an address is never enough. */
    public function isFactPage(string $brandId, ?int $categoryId, BrandAddress $page): bool
    {
        // The most exact address decides: a refused section of a confirmed site stays refused.
        $exact = ($this->sources[$brandId] ?? collect())->filter(static fn (BrandSource $source): bool => $source->address()?->covers($page) ?? false)
            ->sortByDesc(static fn (BrandSource $source): int => substr_count($source->host, '.') * 1000 + strlen($source->path))->first();

        return $exact !== null && in_array($exact->id, array_column($this->facts($brandId, $categoryId), 'id'), true);
    }

    /** @return array{url: string, category: ?Category}|null the address for buyers and the category that decided it */
    public function forBuyers(Brand $brand, ?int $categoryId): ?array
    {
        ['sources' => $sources, 'category' => $category] = $this->nearest(
            $this->confirmed((string) $brand->id)->filter(static fn (BrandSource $source): bool => $source->for_buyers), $categoryId);
        if ($sources !== []) {
            return ['url' => $sources[0]->link(), 'category' => $category];
        }

        return $brand->website_url === null ? null : ['url' => $brand->website_url, 'category' => null];
    }

    /** @return Collection<int, BrandSource> */
    private function confirmed(string $brandId): Collection
    {
        return ($this->sources[$brandId] ?? collect())->filter(static fn (BrandSource $source): bool => $source->state === BrandSourceState::Confirmed);
    }

    /**
     * @param  Collection<int, BrandSource>  $sources
     * @return array{sources: list<BrandSource>, category: ?Category}
     */
    private function nearest(Collection $sources, ?int $categoryId): array
    {
        $own = $sources->filter(static fn (BrandSource $source): bool => ! $source->for_all_categories);
        $seen = [];
        while ($categoryId !== null && ! isset($seen[$categoryId]) && $own->isNotEmpty()) {
            $found = $own->filter(static fn (BrandSource $source): bool => $source->categories->contains('id', $categoryId))->values();
            if ($found->isNotEmpty()) {
                return ['sources' => $found->all(), 'category' => $found[0]->categories->firstWhere('id', $categoryId)];
            }
            $seen[$categoryId] = true;
            $categoryId = $this->parents[$categoryId] ?? null;
        }

        return ['sources' => [], 'category' => null];
    }
}
