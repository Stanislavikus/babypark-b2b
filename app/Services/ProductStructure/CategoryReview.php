<?php

namespace App\Services\ProductStructure;

use App\Enums\ProductLifecycleStatus;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductPreparation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\BrandManager;
use App\Services\Catalog\ProductCategoryTreeOptions;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Categories of the products of a shop, checked by `CategoryByName`. A person accepts proposals and answers one question for each
 * cause, a type of goods or a brand; the answer is kept and holds for every later product. Nothing here asks an AI.
 */
final class CategoryReview
{
    public const int CHECKED = 2000;

    private const int CHUNK = 500;

    private const string KEY = 'category';

    public function __construct(
        private readonly WorkspaceAuthorization $authorization,
        private readonly ProductCategoryTreeOptions $categories,
        private readonly BrandManager $brands,
    ) {}

    /**
     * @return array{
     *     total: int, checked: int, right: int,
     *     proposals: array<string, array{from: int|null, to: int, products: list<array<string, mixed>>}>,
     *     questions: array<string, array{cause: string, key: string, label: string, products: list<array<string, mixed>>}>
     * } numbers count products of sources; the newest products first, a question with the most products first
     */
    public function read(Workspace $workspace): array
    {
        $byName = CategoryByName::in((string) $workspace->id);
        $active = $this->categories->selectableOptions((string) $workspace->id);
        $brands = Brand::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->pluck('name', 'id')->all();
        $result = ['total' => $this->products($workspace)->whereNotNull('data_source_id')->count(), 'checked' => 0, 'right' => 0, 'proposals' => [], 'questions' => []];
        foreach ($this->products($workspace)->orderByRaw('data_source_id is null')->latest('id')->limit(self::CHECKED)->get([...CategoryByName::COLUMNS, 'data_source_id'])->chunk(self::CHUNK) as $products) {
            foreach ($byName->read($products) as $id => ['name' => $name, 'type' => $stated, 'brand' => $brandId, 'category' => $found]) {
                $product = $products->find($id);
                $now = $product->category_id === null ? null : (int) $product->category_id;
                // The category of a card made by hand or from a file was chosen by a person: it is only doubted, never asked about.
                $isFromSource = $product->data_source_id !== null;
                $result['checked'] += (int) $isFromSource;
                if ($now !== null && ($product->category_confirmed || ($found !== null && $byName->agrees($now, $found)))) {
                    $result['right'] += (int) $isFromSource;

                    continue;
                }

                $type = $stated === null ? null : (string) $stated['words'][NameSettings::languages()[0]];
                $row = ['id' => $id, 'sku' => (string) $product->sku, 'name' => $name, 'now' => $now, 'reason' => $type ?? ($brands[$brandId] ?? '')];
                if ($found !== null && isset($active[$found])) {
                    $key = ($now ?? 0).'-'.$found;
                    $result['proposals'][$key] ??= ['from' => $now, 'to' => $found, 'products' => []];
                    $result['proposals'][$key]['products'][] = $row;

                    continue;
                }

                if (! $isFromSource) {
                    continue;
                }
                [$cause, $key, $label] = match (true) {
                    $type !== null => ['type', (string) $stated['id'], $type],
                    $brandId !== null => ['brand', $brandId, (string) $brands[$brandId]],
                    default => ['product', (string) $id, $name],
                };
                $result['questions'][$cause.'-'.$key] ??= ['cause' => $cause, 'key' => $key, 'label' => $label, 'products' => []];
                $result['questions'][$cause.'-'.$key]['products'][] = $row;
            }
        }
        foreach (['proposals', 'questions'] as $list) {
            uasort($result[$list], static fn (array $a, array $b): int => count($b['products']) <=> count($a['products']));
        }

        return $result;
    }

    /**
     * Puts products into the category proposed now, whatever the screen has shown before.
     *
     * @param  list<int>|null  $ids  null means every proposal
     * @return list<int> products that were changed
     */
    public function accept(User $actor, Workspace $workspace, ?array $ids = null): array
    {
        $this->authorize($actor, $workspace);

        return DB::transaction(function () use ($workspace, $ids): array {
            $changed = [];
            foreach ($this->read($workspace)['proposals'] as ['to' => $to, 'products' => $products]) {
                foreach ($products as $row) {
                    if (($ids === null || in_array($row['id'], $ids, true)) && $this->move($workspace, $row['id'], $row['now'], $to)) {
                        $changed[] = $row['id'];
                    }
                }
            }

            return $changed;
        });
    }

    /** The answer for one product: the category a person has chosen, or the one it has now. It is not asked about again. */
    public function choose(User $actor, Workspace $workspace, int $productId, ?int $categoryId): void
    {
        $this->authorize($actor, $workspace);
        $product = $this->products($workspace)->findOrFail($productId, CategoryByName::COLUMNS);
        $now = $product->category_id === null ? null : (int) $product->category_id;
        $categoryId ??= $now;
        if ($categoryId !== $now || $categoryId === null) {
            $this->assertCategory($workspace, $categoryId);
        }
        DB::transaction(fn (): bool => $this->move($workspace, $productId, $now, (int) $categoryId, confirmed: true));
    }

    /** Every product of this type of goods belongs to the category, now and later. */
    public function answerType(User $actor, Workspace $workspace, string $typeId, int $categoryId): void
    {
        $this->authorize($actor, $workspace);
        $this->assertCategory($workspace, $categoryId);
        ProcessVersions::of(NameSettings::class)->amend($actor, $workspace, static fn (array $settings): array => [
            ...$settings,
            'types' => array_map(static fn (array $row): array => $row['id'] === $typeId ? [...$row, 'category' => $categoryId] : $row, $settings['types']),
        ]);
    }

    /** Products of this brand whose name states no type belong to the category, now and later. */
    public function answerBrand(User $actor, Workspace $workspace, string $brandId, int $categoryId): void
    {
        $this->authorize($actor, $workspace);
        $this->assertCategory($workspace, $categoryId);
        $brand = Brand::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->findOrFail($brandId);
        $this->brands->update($actor, $workspace, $brand, ['name' => $brand->name, 'category_id' => $categoryId]);
    }

    /** @return list<array{id: int, sku: string, name: string, before: int|null, after: int}> changes that still stand, the latest first */
    public function changes(Workspace $workspace): array
    {
        $rows = ProductPreparation::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNull('undone_at')
            ->whereNotNull('changes->'.self::KEY)->with(['product' => static fn ($query) => $query->withoutGlobalScopes()->select(['id', 'sku', 'name', 'category_id'])])
            ->latest('updated_at')->limit(self::CHECKED)->get();
        $result = [];
        foreach ($rows as $row) {
            $change = $row->changes[self::KEY];
            if ($row->product !== null && (int) $row->product->category_id === (int) $change['after']) {
                $result[] = ['id' => (int) $row->product_id, 'sku' => (string) $row->product->sku, 'name' => (string) $row->product->name,
                    'before' => $change['before'] === null ? null : (int) $change['before'], 'after' => (int) $change['after']];
            }
        }

        return $result;
    }

    /**
     * Returns the former categories. A category somebody has changed since stays.
     *
     * @param  list<int>  $ids
     */
    public function undo(User $actor, Workspace $workspace, array $ids): int
    {
        $this->authorize($actor, $workspace);

        return DB::transaction(function () use ($workspace, $ids): int {
            $count = 0;
            foreach ($this->changes($workspace) as $change) {
                if (! in_array($change['id'], $ids, true)) {
                    continue;
                }
                $product = $this->products($workspace)->lockForUpdate()->find($change['id']);
                if ($product === null || (int) $product->category_id !== $change['after']) {
                    continue;
                }
                $product->update(['category_id' => $change['before'], 'category_confirmed' => false]);
                $preparation = ProductPreparation::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $product->id)->sole();
                $left = array_diff_key($preparation->changes, [self::KEY => true]);
                $left === [] ? $preparation->delete() : $preparation->update(['changes' => $left]);
                $count++;
            }

            return $count;
        });
    }

    private function move(Workspace $workspace, int $productId, ?int $from, int $to, bool $confirmed = false): bool
    {
        $product = $this->products($workspace)->lockForUpdate()->find($productId);
        // Somebody was faster.
        if ($product === null || ($product->category_id === null ? null : (int) $product->category_id) !== $from) {
            return false;
        }
        $product->update(['category_id' => $to, 'category_confirmed' => $confirmed]);
        if ($from !== $to) {
            $preparation = ProductPreparation::withoutWorkspaceScope()->firstOrNew(['workspace_id' => $workspace->id, 'product_id' => $productId]);
            $changes = $preparation->undone_at === null ? ($preparation->changes ?? []) : [];
            $preparation->fill(['changes' => [...$changes, self::KEY => ['before' => $from, 'after' => $to]], 'undone_at' => null])->save();
        }

        return true;
    }

    /** @return Builder<Product> */
    private function products(Workspace $workspace): Builder
    {
        return Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('lifecycle_status', '!=', ProductLifecycleStatus::Archived);
    }

    private function assertCategory(Workspace $workspace, ?int $categoryId): void
    {
        if ($categoryId === null || ! array_key_exists($categoryId, $this->categories->selectableOptions((string) $workspace->id))) {
            throw ValidationException::withMessages(['category' => __('categories_page.unknown_category')]);
        }
    }

    private function authorize(User $actor, Workspace $workspace): void
    {
        if (! $this->authorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_PRODUCTS)) {
            throw new AuthorizationException;
        }
    }
}
