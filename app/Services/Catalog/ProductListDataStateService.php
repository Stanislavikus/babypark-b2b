<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductTypeGroupPlacement;
use App\Services\ProductStructure\ProductCompletenessService;
use App\Support\Catalog\ProductListDataStateSummary;
use App\Support\ProductStructure\ProductCompletenessProjection;
use Illuminate\Support\Collection;

final class ProductListDataStateService
{
    /** Without these a product is not complete, whatever else is filled. The other basic checks are recommended. */
    private const array REQUIRED_BASIC = ['Назва', 'Категорія'];

    public function __construct(
        private readonly ProductCompletenessService $productCompletenessService,
        private readonly ProductMediaReadService $productMediaReadService,
    ) {}

    /**
     * @param  Collection<int, Product>  $products
     * @param  string  $locale  INTERFACE language of the field labels in the summary. It is not passed on
     *                          to the completeness check: which stored values count as filled is decided
     *                          by the workspace's primary content locale.
     * @return array<int, ProductListDataStateSummary>
     */
    public function summarizeForProducts(Collection $products, string $locale = 'uk'): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $workspaceIds = $products->pluck('workspace_id')->unique()->values();
        if ($workspaceIds->count() !== 1) {
            throw new \InvalidArgumentException('Product list data state can only be summarized for one workspace at a time.');
        }

        $mediaByProductId = $this->productMediaReadService->orderedUrlsByProductId($products);
        $structureByProductId = $this->productCompletenessService->projectMany($products);
        $bindingLabels = $this->bindingLabelsForProjections($structureByProductId, $locale);

        $summaries = [];
        foreach ($products as $product) {
            $summaries[(int) $product->id] = $this->summarizeProduct(
                $product,
                $mediaByProductId[(int) $product->id] ?? [],
                $structureByProductId[(int) $product->id] ?? null,
                $bindingLabels,
            );
        }

        return $summaries;
    }

    /**
     * @param  list<string>  $mediaUrls
     * @param  array<string, string>  $bindingLabels
     */
    private function summarizeProduct(
        Product $product,
        array $mediaUrls,
        ?ProductCompletenessProjection $structure,
        array $bindingLabels,
    ): ProductListDataStateSummary {
        $basicChecks = [
            'Назва' => filled($product->name),
            'Категорія' => $product->category_id !== null,
            'Бренд' => $product->brand_id !== null,
            'Опис' => filled(strip_tags((string) $product->description)),
            'Медіа' => $mediaUrls !== [],
        ];

        $structureFilled = $structure?->filledCount ?? 0;
        $structureTotal = $structure?->requiredCount ?? 0;
        $missingProduct = $structure !== null ? count($structure->missingProductBindingIds) : 0;
        $missingVariant = $structure !== null ? count($structure->missingVariantCells) : 0;

        $requiredBasic = array_intersect_key($basicChecks, array_flip(self::REQUIRED_BASIC));
        $recommended = array_diff_key($basicChecks, $requiredBasic);

        $percentage = $this->percentage(
            requiredFilled: count(array_filter($requiredBasic)) + $structureFilled,
            requiredTotal: count($requiredBasic) + $structureTotal,
            recommendedFilled: count(array_filter($recommended)),
            recommendedTotal: count($recommended),
        );

        $redIssues = [];
        if (! $basicChecks['Назва']) {
            $redIssues[] = 'Назва';
        }
        if (! $basicChecks['Категорія']) {
            $redIssues[] = 'Категорія';
        }

        $structureMissingLabels = [];
        if ($structure !== null) {
            foreach ($structure->missingProductBindingIds as $bindingId) {
                $structureMissingLabels[] = $bindingLabels[$bindingId] ?? $bindingId;
            }

            foreach ($structure->missingVariantCells as $cell) {
                $bindingId = (string) $cell['field_binding_id'];
                $structureMissingLabels[] = $bindingLabels[$bindingId] ?? $bindingId;
            }
        }

        $structureMissingLabels = array_values(array_unique($structureMissingLabels));
        if ($missingProduct + $missingVariant > 0) {
            array_push($redIssues, ...$structureMissingLabels);
        }

        $yellowIssues = [];
        if ($redIssues === []) {
            if (! $basicChecks['Бренд']) {
                $yellowIssues[] = 'Бренд';
            }
            if (! $basicChecks['Опис']) {
                $yellowIssues[] = 'Опис';
            }
            if (! $basicChecks['Медіа']) {
                $yellowIssues[] = 'Медіа';
            }
        }

        $missing = array_values(array_unique([
            ...array_keys(array_filter($basicChecks, static fn (bool $isFilled): bool => ! $isFilled)),
            ...$structureMissingLabels,
        ]));

        $band = match (true) {
            $redIssues !== [] => 'red',
            $yellowIssues !== [] => 'yellow',
            default => 'green',
        };

        $seoChecks = $this->seoChecks($product);

        return new ProductListDataStateSummary(
            percentage: $percentage,
            band: $band,
            redIssueCount: count($redIssues),
            yellowIssueCount: count($yellowIssues),
            missing: $missing,
            attributesFilled: $structureFilled,
            attributesTotal: $structureTotal,
            missingAttributes: $structureMissingLabels,
            seoPercentage: (int) round(100 * count(array_filter($seoChecks)) / count($seoChecks)),
            seoMissing: array_keys(array_filter($seoChecks, static fn (bool $isDone): bool => ! $isDone)),
        );
    }

    /**
     * Only what the platform knows for certain (ADR-099). Use of keywords joins when their data is real.
     *
     * @return array<string, bool>
     */
    private function seoChecks(Product $product): array
    {
        // A tag may be the only thing between two words.
        $description = html_entity_decode(strip_tags(str_replace('<', ' <', (string) $product->description)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return [
            'meta_title' => filled($product->meta_title),
            'meta_description' => filled($product->meta_description),
            'description' => preg_match_all('/[\p{L}\p{N}]+(?:[\'’ʼ-][\p{L}\p{N}]+)*/u', $description) >= (int) config('product_completeness.seo_description_words'),
        ];
    }

    /**
     * Completeness with a ceiling (ADR-015): required data leads up to the ceiling, only then
     * recommended data adds the rest. A product without a required value never looks almost ready.
     */
    private function percentage(int $requiredFilled, int $requiredTotal, int $recommendedFilled, int $recommendedTotal): int
    {
        $requiredShare = (int) config('product_completeness.required_share');

        if ($requiredFilled < $requiredTotal) {
            return min(
                (int) config('product_completeness.incomplete_ceiling'),
                (int) round($requiredShare * $requiredFilled / $requiredTotal),
            );
        }

        if ($recommendedTotal === 0) {
            return 100;
        }

        return $requiredShare + (int) round((100 - $requiredShare) * $recommendedFilled / $recommendedTotal);
    }

    /**
     * @param  array<int, ProductCompletenessProjection>  $projections
     * @return array<string, string>
     */
    private function bindingLabelsForProjections(array $projections, string $locale): array
    {
        $bindingIds = collect($projections)
            ->flatMap(fn (ProductCompletenessProjection $projection): array => [
                ...$projection->missingProductBindingIds,
                ...collect($projection->missingVariantCells)->pluck('field_binding_id')->all(),
            ])
            ->unique()
            ->values();

        if ($bindingIds->isEmpty()) {
            return [];
        }

        $workspaceId = collect($projections)->first()?->workspaceId;
        if ($workspaceId === null) {
            return [];
        }

        $placements = ProductTypeGroupPlacement::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereHas('fieldPlacements', fn ($query) => $query->withoutGlobalScopes()
                ->whereIn('field_binding_id', $bindingIds))
            ->with([
                'fieldPlacements' => fn ($query) => $query->withoutGlobalScopes()
                    ->whereIn('field_binding_id', $bindingIds),
                'fieldPlacements.fieldBinding.fieldDefinition' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->get();

        $labels = [];
        foreach ($placements as $placement) {
            foreach ($placement->fieldPlacements as $fieldPlacement) {
                $bindingId = (string) $fieldPlacement->field_binding_id;
                if (! $bindingIds->contains($bindingId)) {
                    continue;
                }

                $definition = $fieldPlacement->fieldBinding?->fieldDefinition;
                $labels[$bindingId] = (string) (
                    $definition?->localized_labels[$locale]
                    ?? $definition?->localized_labels['uk']
                    ?? $definition?->localized_labels['en']
                    ?? $definition?->code
                    ?? $bindingId
                );
            }
        }

        return $labels;
    }
}
