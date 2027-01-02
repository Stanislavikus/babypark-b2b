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
use App\Services\Catalog\Classification\CategoryDecision;
use App\Services\Catalog\Classification\CategoryHistory;
use App\Services\Catalog\Classification\CategoryRules;
use App\Services\Catalog\Classification\CategorySource;
use App\Services\Catalog\Classification\CategoryState;
use App\Services\Catalog\ProductCategoryTreeOptions;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        private readonly BrandManager $brands,
        private readonly CategoryRules $rules,
        private readonly CategoryHistory $history,
    ) {}

    /**
     * @return array{
     *     total: int, checked: int, right: int,
     *     proposals: array<string, array{from: int|null, to: int, products: list<array<string, mixed>>}>,
     *     questions: array<string, array{cause: string, key: string, label: string, products: list<array<string, mixed>>}>,
     *     unchecked: array<int, list<array<string, mixed>>>
     * } numbers count products of sources; the newest products first, a question with the most products first;
     *  unchecked are products by category that nothing speaks against and no person has confirmed
     */
    public function read(Workspace $workspace): array
    {
        $byName = CategoryByName::in((string) $workspace->id);
        $active = app(ProductCategoryTreeOptions::class)->selectableOptions((string) $workspace->id);
        $brands = Brand::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->pluck('name', 'id')->all();
        $result = ['total' => $this->products($workspace)->whereNotNull('data_source_id')->count(), 'checked' => 0, 'right' => 0, 'proposals' => [], 'questions' => [], 'unchecked' => []];
        foreach ($this->products($workspace)->orderByRaw('data_source_id is null')->latest('id')->limit(self::CHECKED)->get([...CategoryByName::COLUMNS, 'data_source_id'])->chunk(self::CHUNK) as $products) {
            foreach ($byName->read($products) as $id => ['name' => $name, 'type' => $stated, 'brand' => $brandId, 'category' => $found, 'ground' => $ground]) {
                $product = $products->find($id);
                $now = $product->category_id === null ? null : (int) $product->category_id;
                // The category of a card made by hand or from a file was chosen by a person: it is only doubted, never asked about.
                $isFromSource = $product->data_source_id !== null;
                $type = $stated === null ? null : (string) $stated['words'][NameSettings::languages()[0]];
                $row = ['id' => $id, 'sku' => (string) $product->sku, 'name' => $name, 'now' => $now, 'version' => (int) $product->category_version,
                    'reason' => $type ?? ($brands[$brandId] ?? ''), 'ground' => $ground];
                $result['checked'] += (int) $isFromSource;
                if ($now !== null && ($product->category_confirmed || ($found !== null && $byName->agrees($now, $found)))) {
                    $result['right'] += (int) $isFromSource;
                    if (! $product->category_confirmed && isset($active[$now])) {
                        $result['unchecked'][$now][] = $row;
                    }

                    continue;
                }

                if ($found !== null && isset($active[$found])) {
                    $key = ($now ?? 0).'-'.$found;
                    $result['proposals'][$key] ??= ['from' => $now, 'to' => $found, 'products' => []];
                    $result['proposals'][$key]['products'][] = $row;

                    continue;
                }

                if (! $isFromSource) {
                    if ($now !== null && isset($active[$now])) {
                        $result['unchecked'][$now][] = $row;
                    }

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

        uasort($result['unchecked'], static fn (array $a, array $b): int => count($b) <=> count($a));

        return $result;
    }

    /**
     * Puts products into the category a person has looked at. A product that was changed, is proposed for another category or has
     * appeared since then is left for the next look.
     *
     * @param  array<int, array{to: int, version: int}>  $viewed  by product
     * @param  list<int>  $seen  products whose rows were on the screen: a person has confirmed them, the others follow the rule only
     * @return array{changed: list<int>, stale: int}
     */
    public function accept(User $actor, Workspace $workspace, array $viewed, array $seen = []): array
    {
        $this->authorize($actor, $workspace);

        return $this->whileTreeStands($workspace, function () use ($actor, $workspace, $viewed, $seen): array {
            $changed = [];
            $seen = array_fill_keys($seen, true);
            $decisionId = (string) Str::uuid();
            foreach ($this->read($workspace)['proposals'] as ['to' => $to, 'products' => $products]) {
                foreach ($products as $row) {
                    if (($viewed[$row['id']] ?? null) !== ['to' => $to, 'version' => $row['version']]) {
                        continue;
                    }
                    $rule = $this->rules->current((string) $workspace->id, ...$row['ground']);
                    $decision = isset($seen[$row['id']]) ? CategoryDecision::byPerson($actor, 'review', CategorySource::Rule, $rule, $decisionId) : CategoryDecision::byRule($rule, 'review', $actor);
                    if ($this->move($workspace, $row['id'], $row['version'], $to, $decision)) {
                        $changed[] = $row['id'];
                    }
                }
            }

            return ['changed' => $changed, 'stale' => count($viewed) - count($changed)];
        });
    }

    /**
     * The answer for one product: the category a person has chosen, or the one it has now. It is not asked about again.
     *
     * @param  int  $version  of the category the person has looked at
     */
    public function choose(User $actor, Workspace $workspace, int $productId, ?int $categoryId, int $version): void
    {
        $this->authorize($actor, $workspace);
        $this->whileTreeStands($workspace, function () use ($actor, $workspace, $productId, $categoryId, $version): void {
            $product = $this->products($workspace)->findOrFail($productId, CategoryByName::COLUMNS);
            $categoryId ??= $product->category_id === null ? null : (int) $product->category_id;
            // Also the category the product already has may have been switched off.
            $this->assertCategory($workspace, $categoryId);
            if (! $this->move($workspace, $productId, $version, (int) $categoryId, CategoryDecision::byPerson($actor, 'review'))) {
                throw ValidationException::withMessages(['category' => __('categories_page.stale_one')]);
            }
        });
    }

    /**
     * A person has looked at these products of one category and says that they belong there. Who proposed the category stays known.
     *
     * @param  array<int, int>  $viewed  product => version of its category on the screen
     * @return array{changed: list<int>, stale: int}
     */
    public function confirm(User $actor, Workspace $workspace, int $categoryId, array $viewed): array
    {
        $this->authorize($actor, $workspace);

        return $this->whileTreeStands($workspace, function () use ($actor, $workspace, $categoryId, $viewed): array {
            $this->assertCategory($workspace, $categoryId);
            $changed = [];
            $decisionId = (string) Str::uuid();
            foreach ($this->products($workspace)->whereKey(array_keys($viewed))->where('category_id', $categoryId)->orderBy('id')->lockForUpdate()->get() as $product) {
                if ($product->category_version !== $viewed[$product->id] || $product->category_confirmed) {
                    continue;
                }
                $last = $this->history->current($product);
                $product->decideCategory(CategoryDecision::byPerson($actor, 'confirmed', $last->source ?? CategorySource::Unknown, $last?->rule(), $decisionId))->save();
                $changed[] = (int) $product->id;
            }

            return ['changed' => $changed, 'stale' => count($viewed) - count($changed)];
        });
    }

    /** A person takes back the word about the category. The category stays, but it is not confirmed any more. */
    public function revoke(User $actor, Workspace $workspace, int $productId, int $version): bool
    {
        $this->authorize($actor, $workspace);

        return $this->whileTreeStands($workspace, function () use ($actor, $workspace, $productId, $version): bool {
            $product = $this->products($workspace)->lockForUpdate()->findOrFail($productId);
            $last = $this->history->current($product);
            if ($last === null || $last->version !== $version || $last->state !== CategoryState::Verified) {
                return false;
            }

            return $product->decideCategory(CategoryDecision::revoked($actor, $last->source, $last->rule()))->save();
        });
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

    /** @return list<array{id: int, sku: string, name: string, before: int|null, after: int, version: int}> changes nobody has decided about since, the latest first */
    public function changes(Workspace $workspace): array
    {
        $rows = ProductPreparation::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNull('undone_at')
            ->whereNotNull('changes->'.self::KEY)->with(['product' => static fn ($query) => $query->withoutGlobalScopes()->select(['id', 'sku', 'name', 'category_id', 'category_version'])])
            ->latest('updated_at')->limit(self::CHECKED)->get();
        $result = [];
        foreach ($rows as $row) {
            $change = $row->changes[self::KEY];
            if ($row->product !== null && (int) $row->product->category_id === (int) $change['after'] && $row->product->category_version === (int) ($change['version'] ?? 1)) {
                $result[] = ['id' => (int) $row->product_id, 'sku' => (string) $row->product->sku, 'name' => (string) $row->product->name,
                    'before' => $change['before'] === null ? null : (int) $change['before'], 'after' => (int) $change['after'], 'version' => $row->product->category_version];
            }
        }

        return $result;
    }

    /**
     * Returns the former categories. A category somebody has changed or confirmed since stays.
     *
     * @param  array<int, int>  $viewed  product => version of its category on the screen
     * @return array{changed: list<int>, stale: int}
     */
    public function undo(User $actor, Workspace $workspace, array $viewed): array
    {
        $this->authorize($actor, $workspace);

        return DB::transaction(function () use ($actor, $workspace, $viewed): array {
            $changed = [];
            foreach ($this->changes($workspace) as $change) {
                if (($viewed[$change['id']] ?? null) !== $change['version']) {
                    continue;
                }
                $product = $this->products($workspace)->lockForUpdate()->find($change['id']);
                if ($product === null || $product->category_version !== $change['version']) {
                    continue;
                }
                $product->decideCategory(CategoryDecision::unchecked($actor, 'undo'))->update(['category_id' => $change['before']]);
                $preparation = ProductPreparation::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $product->id)->sole();
                $left = array_diff_key($preparation->changes, [self::KEY => true]);
                $left === [] ? $preparation->delete() : $preparation->update(['changes' => $left]);
                $changed[] = $change['id'];
            }

            return ['changed' => $changed, 'stale' => count($viewed) - count($changed)];
        });
    }

    private function move(Workspace $workspace, int $productId, int $version, int $to, CategoryDecision $decision): bool
    {
        $product = $this->products($workspace)->lockForUpdate()->find($productId);
        // Somebody was faster.
        if ($product === null || $product->category_version !== $version) {
            return false;
        }
        $from = $product->category_id === null ? null : (int) $product->category_id;
        $product->decideCategory($decision)->update(['category_id' => $to]);
        if ($from !== $to) {
            $preparation = ProductPreparation::withoutWorkspaceScope()->firstOrNew(['workspace_id' => $workspace->id, 'product_id' => $productId]);
            $changes = $preparation->undone_at === null ? ($preparation->changes ?? []) : [];
            $preparation->fill(['changes' => [...$changes, self::KEY => ['before' => $from, 'after' => $to, 'version' => $product->category_version]], 'undone_at' => null])->save();
        }

        return true;
    }

    /**
     * The tree is changed under a lock of the company, so a category checked here stays active until the decision is written.
     *
     * @template T
     *
     * @param  \Closure(): T  $decide
     * @return T
     */
    private function whileTreeStands(Workspace $workspace, \Closure $decide): mixed
    {
        return DB::transaction(static function () use ($workspace, $decide): mixed {
            Workspace::query()->whereKey($workspace->id)->sharedLock()->value('id');

            return $decide();
        });
    }

    /** @return Builder<Product> */
    private function products(Workspace $workspace): Builder
    {
        return Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('lifecycle_status', '!=', ProductLifecycleStatus::Archived);
    }

    private function assertCategory(Workspace $workspace, ?int $categoryId): void
    {
        if ($categoryId === null || ! array_key_exists($categoryId, app(ProductCategoryTreeOptions::class)->selectableOptions((string) $workspace->id))) {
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
