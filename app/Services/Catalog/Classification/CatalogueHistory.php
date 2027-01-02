<?php

namespace App\Services\Catalog\Classification;

use App\Models\Category;
use App\Models\CategoryCatalogue;
use App\Models\CategoryNodeVersion;
use App\Services\Classification\ClassificationQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Versions of the category tree of a shop. One action of a person is one version, however many categories it touched. */
final class CatalogueHistory
{
    private int $depth = 0;

    /** @var array<string, array<int, true>> workspace => categories changed by the running action */
    private array $changed = [];

    public function __construct(private readonly ClassificationQueue $queue) {}

    /**
     * @template T
     *
     * @param  \Closure(): T  $action
     * @return T
     */
    public function asOneVersion(\Closure $action): mixed
    {
        return DB::transaction(function () use ($action): mixed {
            $this->depth++;
            try {
                $result = $action();
                if ($this->depth === 1) {
                    foreach ($this->changed as $workspaceId => $ids) {
                        $this->write((string) $workspaceId, array_keys($ids));
                    }
                }

                return $result;
            } finally {
                if (--$this->depth === 0) {
                    $this->changed = [];
                }
            }
        });
    }

    /** Called by `Category` in the transaction that has changed it. */
    public function changed(Category $category): void
    {
        if ($this->depth > 0) {
            $this->changed[(string) $category->workspace_id][(int) $category->id] = true;

            return;
        }
        $this->write((string) $category->workspace_id, [(int) $category->id]);
    }

    public function catalogue(string $workspaceId, bool $lock = false): CategoryCatalogue
    {
        $find = static fn () => CategoryCatalogue::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->when($lock, static fn ($query) => $query->sharedLock())->first();

        return $find() ?? tap(CategoryCatalogue::withoutWorkspaceScope()->createOrFirst(['workspace_id' => $workspaceId]))->refresh();
    }

    /** @return Collection<int, CategoryNodeVersion> every category there was at this version, archived ones included, by id */
    public function treeAt(string $workspaceId, int $version): Collection
    {
        $last = CategoryNodeVersion::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('tree_version', '<=', $version)
            ->groupBy('category_id')->selectRaw('category_id, max(tree_version) as last_version');

        return CategoryNodeVersion::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->joinSub($last, 'latest', static fn ($join) => $join->on('latest.category_id', '=', 'category_node_versions.category_id')->on('latest.last_version', '=', 'category_node_versions.tree_version'))
            ->orderBy('category_node_versions.category_id')->get('category_node_versions.*')->keyBy('category_id');
    }

    /** @param list<int> $categoryIds */
    private function write(string $workspaceId, array $categoryIds): void
    {
        $catalogue = $this->catalogue($workspaceId);
        $before = $this->treeAt($workspaceId, PHP_INT_MAX);
        $categories = Category::withoutGlobalScopes()->whereKey($categoryIds)->orderBy('id')->get();
        $parents = Category::withoutGlobalScopes()->whereKey($categories->pluck('parent_id')->filter()->all())->pluck('public_id', 'id');
        $rows = [];
        foreach ($categories as $category) {
            $row = ['public_id' => (string) $category->public_id, 'parent_public_id' => $category->parent_id === null ? null : (string) $parents[$category->parent_id],
                'name' => (string) $category->name, 'is_active' => $category->is_active && $category->archived_at === null];
            // An order of categories is not a fact about them.
            if ($row !== $before->get((int) $category->id)?->only(['public_id', 'parent_public_id', 'name', 'is_active'])) {
                $rows[] = [...$row, 'category_id' => (int) $category->id];
            }
        }
        if ($rows === []) {
            return;
        }
        CategoryCatalogue::withoutWorkspaceScope()->whereKey($catalogue->id)->increment('tree_version');
        $version = (int) CategoryCatalogue::withoutWorkspaceScope()->whereKey($catalogue->id)->value('tree_version');
        foreach ($rows as $row) {
            CategoryNodeVersion::withoutWorkspaceScope()->create([...$row, 'workspace_id' => $workspaceId, 'tree_version' => $version, 'actor_id' => Auth::id()]);
        }
        $this->queue->treeChanged($workspaceId, $version);
    }
}
