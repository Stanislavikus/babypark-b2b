<?php

namespace App\Services\Catalog\Classification;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductCategoryVersion;
use App\Services\Classification\ClassificationQueue;
use Illuminate\Support\Facades\DB;

/** Every change of the category of a product and every word of a person about it. `Product::save()` writes here in its own transaction. */
final class CategoryHistory
{
    public const string SET = 'set';

    public const string UNASSIGN = 'unassign';

    /** There has never been a category. Only the first version of a product may say so. */
    public const string UNCLASSIFIED = 'unclassified';

    /** The category has disappeared without a decision of a person. This is a question, not a fact to pass on. */
    public const string LOST = 'lost';

    public function __construct(private readonly CatalogueHistory $catalogue, private readonly ClassificationQueue $queue) {}

    public function record(Product $product, CategoryDecision $decision): ProductCategoryVersion
    {
        $workspaceId = (string) $product->workspace_id;
        $category = $product->category_id === null ? null : Category::withoutGlobalScopes()->where('workspace_id', $workspaceId)->findOrFail($product->category_id);
        $operation = match (true) {
            $category !== null => self::SET,
            $decision->actor !== null => self::UNASSIGN,
            default => self::LOST,
        };

        return $this->write($product, $operation, $category, $decision);
    }

    /** The first version of a product that has never had a category. Called when it is linked to a receiver. */
    public function begin(Product $product): ?ProductCategoryVersion
    {
        return DB::transaction(function () use ($product): ?ProductCategoryVersion {
            $locked = Product::withoutWorkspaceScope()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            return (int) $locked->category_version > 0 || $locked->category_id !== null ? null : $this->write($locked, self::UNCLASSIFIED, null, CategoryDecision::unknown());
        });
    }

    public function current(Product $product): ?ProductCategoryVersion
    {
        return ProductCategoryVersion::withoutWorkspaceScope()->where('product_id', $product->id)->latest('version')->first();
    }

    private function write(Product $product, string $operation, ?Category $category, CategoryDecision $decision): ProductCategoryVersion
    {
        $workspaceId = (string) $product->workspace_id;
        // The row of the product is locked by this update, so two changes never get one version.
        DB::table('products')->where('id', $product->id)->increment('category_version');
        $number = (int) DB::table('products')->where('id', $product->id)->value('category_version');
        $product->setAttribute('category_version', $number);
        $product->syncOriginalAttribute('category_version');
        $isRemoved = $operation === self::UNASSIGN;
        $version = ProductCategoryVersion::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_id' => $product->id,
            'version' => $number,
            'operation' => $operation,
            'category_id' => $category?->id,
            'category_public_id' => $category?->public_id,
            'tree_version' => $this->catalogue->catalogue($workspaceId, lock: true)->tree_version,
            'source' => $isRemoved ? CategorySource::Person : $decision->source,
            'state' => $isRemoved ? CategoryState::NotApplicable : $decision->state,
            'decision_id' => $decision->id ?? ($isRemoved ? (string) str()->uuid() : null),
            'decided_by' => $decision->actor?->id,
            'actor_ref' => $decision->state === CategoryState::Unverified && ! $isRemoved ? null : ActorReference::of($workspaceId, $decision->actor),
            'origin_actor_ref' => $isRemoved ? null : ActorReference::of($workspaceId, $decision->originActor),
            'decided_at' => $decision->state === CategoryState::Unverified && ! $isRemoved ? null : now(),
            'rule_id' => $decision->rule?->id,
            'rule_version' => $decision->rule?->version,
            'cause' => $decision->cause,
        ]);
        $this->queue->assignmentChanged($version);

        return $version;
    }
}
