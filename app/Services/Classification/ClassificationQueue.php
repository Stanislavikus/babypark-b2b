<?php

namespace App\Services\Classification;

use App\Models\ClassificationConnection;
use App\Models\ClassificationDelivery;
use App\Models\ClassificationLink;
use App\Models\ProductCategoryVersion;
use Illuminate\Support\Str;

/** Writes what has to be sent in the transaction of the change itself, also while sending is off. */
final class ClassificationQueue
{
    public function treeChanged(string $workspaceId, int $version): void
    {
        foreach (ClassificationConnection::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('is_open', true)->get() as $connection) {
            $this->tree($connection, $version);
        }
    }

    public function assignmentChanged(ProductCategoryVersion $version): void
    {
        $links = ClassificationLink::withoutWorkspaceScope()->where('product_id', $version->product_id)->where('is_open', true)->get();
        foreach ($links as $link) {
            $connection = ClassificationConnection::withoutWorkspaceScope()->where('receiver_id', $link->receiver_id)->where('is_open', true)->first();
            if ($connection !== null) {
                $this->assignment($connection, $link, $version);
            }
        }
    }

    public function tree(ClassificationConnection $connection, int $version): void
    {
        $this->add($connection, ClassificationDelivery::TREE, $version, []);
    }

    public function assignment(ClassificationConnection $connection, ClassificationLink $link, ProductCategoryVersion $version): void
    {
        $this->add($connection, (string) $link->id, $version->version, ['link_id' => $link->id, 'batch_id' => $version->decision_id ?? (string) Str::uuid()]);
    }

    /** @param array<string, mixed> $more */
    private function add(ClassificationConnection $connection, string $stream, int $version, array $more): void
    {
        ClassificationDelivery::withoutWorkspaceScope()->firstOrCreate(
            ['connection_id' => $connection->id, 'stream' => $stream, 'version' => $version],
            ['workspace_id' => $connection->workspace_id, ...$more],
        );
    }
}
