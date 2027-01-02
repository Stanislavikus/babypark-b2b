<?php

namespace App\Services\Classification;

use App\Models\CategoryNodeVersion;
use App\Models\ClassificationDelivery;
use App\Models\ProductCategoryVersion;
use App\Services\Catalog\Classification\CatalogueHistory;
use App\Services\Catalog\Classification\CategoryHistory;
use App\Services\Catalog\Classification\CategorySource;
use App\Services\Catalog\Classification\CategoryState;
use Illuminate\Support\Collection;

/** Writes the body of a request from the history alone, so a version says the same whenever it is written. */
final class ClassificationMessage
{
    public function __construct(private readonly CatalogueHistory $catalogue) {}

    /** @throws Unsendable */
    public function write(ClassificationDelivery $delivery): string
    {
        $isTree = $delivery->isTree();
        $body = json_encode([...$this->envelope($delivery), ...($isTree ? $this->tree($delivery) : $this->assignment($delivery))],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($body) > ($isTree ? ClassificationProtocol::MAX_TREE_BYTES : ClassificationProtocol::MAX_ASSIGNMENT_BYTES)) {
            throw new Unsendable($isTree ? 'tree_too_large' : 'assignment_too_large');
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private function envelope(ClassificationDelivery $delivery): array
    {
        $workspaceId = (string) $delivery->workspace_id;

        return [
            'schema_version' => ClassificationProtocol::SCHEMA,
            'environment' => ClassificationProtocol::ENVIRONMENT,
            'connection_id' => (string) $delivery->connection_id,
            'workspace_id' => $workspaceId,
            'catalog_id' => (string) $this->catalogue->catalogue($workspaceId)->id,
            'receiver_id' => (string) $delivery->connection->receiver_id,
            'request_id' => (string) $delivery->id,
        ];
    }

    /** @return array<string, mixed> */
    private function tree(ClassificationDelivery $delivery): array
    {
        $nodes = $this->catalogue->treeAt((string) $delivery->workspace_id, $delivery->version);
        $this->assertTree($nodes);

        return [
            'tree_version' => $delivery->version,
            'complete' => true,
            'count' => $nodes->count(),
            'categories' => $nodes->map(static fn (CategoryNodeVersion $node): array => ['id' => $node->public_id, 'parent_id' => $node->parent_public_id, 'name' => $node->name, 'active' => $node->is_active])->values()->all(),
        ];
    }

    /** @param Collection<int, CategoryNodeVersion> $nodes */
    private function assertTree(Collection $nodes): void
    {
        if ($nodes->isEmpty()) {
            throw new Unsendable('tree_empty');
        }
        if ($nodes->count() > ClassificationProtocol::MAX_NODES) {
            throw new Unsendable('tree_too_large');
        }
        $parents = $nodes->pluck('parent_public_id', 'public_id')->all();
        $good = [];
        foreach ($nodes as $node) {
            if (trim($node->name) === '' || mb_strlen($node->name) > ClassificationProtocol::MAX_NAME) {
                throw new Unsendable('tree_name');
            }
            $way = [];
            for ($id = $node->public_id; $id !== null && ! isset($good[$id]); $id = $parents[$id]) {
                if (isset($way[$id]) || ! array_key_exists($id, $parents)) {
                    throw new Unsendable('tree_broken');
                }
                $way[$id] = true;
            }
            $good += $way;
        }
    }

    /** @return array<string, mixed> */
    private function assignment(ClassificationDelivery $delivery): array
    {
        $fact = ProductCategoryVersion::withoutWorkspaceScope()->where('product_id', $delivery->link->product_id)->where('version', $delivery->version)->firstOrFail();
        if ($fact->operation === CategoryHistory::LOST) {
            // An empty field is not a decision to take the category away.
            throw new Unsendable('category_lost');
        }
        if ($fact->tree_version < 1) {
            throw new Unsendable('tree_empty');
        }
        $isDecided = $fact->state !== CategoryState::Unverified;

        return [
            'batch_id' => (string) $delivery->batch_id,
            'link_id' => (string) $delivery->link_id,
            'template_id' => $delivery->link->template_id,
            'assignment_version' => $fact->version,
            'required_tree_version' => $fact->tree_version,
            'operation' => $fact->operation,
            'category_id' => $fact->category_public_id,
            'source' => $fact->source->value,
            'verification' => [
                'state' => $fact->state->value,
                'decision_id' => $isDecided ? $fact->decision_id : null,
                'actor_ref' => $isDecided ? $fact->actor_ref : null,
                'at' => $isDecided ? $fact->decided_at?->clone()->utc()->format('Y-m-d\TH:i:s\Z') : null,
            ],
            ...($fact->source === CategorySource::Rule ? ['rule' => ['rule_id' => $fact->rule_id, 'rule_version' => $fact->rule_version]] : []),
            ...($fact->operation === CategoryHistory::SET && $fact->origin_actor_ref !== null ? ['origin_actor_ref' => $fact->origin_actor_ref] : []),
        ];
    }
}
