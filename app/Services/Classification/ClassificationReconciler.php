<?php

namespace App\Services\Classification;

use App\Models\ClassificationConnection;
use App\Models\ClassificationLink;
use App\Models\ClassificationReceiver;
use App\Models\ClassificationReconciliation;
use App\Models\ProductCategoryVersion;
use App\Services\Catalog\Classification\CatalogueHistory;
use Illuminate\Support\Facades\DB;

/**
 * Compares three lists pair by pair: what we have, what the receiver really holds, and the list of agreed pairs kept apart from both
 * databases. Equal numbers of rows prove nothing. Our receipts are no evidence either: the receiver may have been restored.
 */
final class ClassificationReconciler
{
    public function __construct(private readonly CatalogueHistory $catalogue) {}

    /**
     * @param  list<array{link_id: string, template_id: int, assignment_version: int, category_id: string|null}>  $held  by the receiver
     * @param  list<array{link_id: string, template_id: int, assignment_version: int}>  $agreed  list kept apart; the version is the last known one
     */
    public function compare(ClassificationReceiver $receiver, array $held, int $heldTreeVersion, array $agreed): ClassificationReconciliation
    {
        return DB::transaction(function () use ($receiver, $held, $heldTreeVersion, $agreed): ClassificationReconciliation {
            $connection = ClassificationConnection::withoutWorkspaceScope()->where('receiver_id', $receiver->id)->where('is_open', true)->lockForUpdate()->firstOrFail();
            $tree = $this->catalogue->catalogue((string) $receiver->workspace_id)->tree_version;
            $ours = $this->ours($receiver);
            $differences = [...$this->repeated($held, 'receiver'), ...$this->repeated($agreed, 'agreed')];
            if ($heldTreeVersion !== $tree) {
                $differences[] = ['kind' => 'tree_version', 'ours' => $tree, 'theirs' => $heldTreeVersion];
            }
            $held = array_column($held, null, 'link_id');
            $agreed = array_column($agreed, null, 'link_id');
            foreach ($ours + $held + $agreed as $id => $any) {
                [$our, $their, $known] = [$ours[$id] ?? null, $held[$id] ?? null, $agreed[$id] ?? null];
                $kind = match (true) {
                    $our === null => 'not_ours',
                    $known === null => 'not_agreed',
                    $their === null => 'missing_at_receiver',
                    (int) $their['template_id'] !== $our['template_id'] || (int) $known['template_id'] !== $our['template_id'] => 'other_card',
                    // Somebody has seen a later version than the one we have now: our own data is old.
                    (int) $known['assignment_version'] > $our['assignment_version'] || (int) $their['assignment_version'] > $our['assignment_version'] => 'we_are_behind',
                    (int) $their['assignment_version'] < $our['assignment_version'] => 'receiver_is_behind',
                    ($their['category_id'] ?: null) !== $our['category_id'] => 'other_category',
                    default => null,
                };
                if ($kind !== null) {
                    $differences[] = ['kind' => $kind, 'link_id' => (string) $id, 'template_id' => (int) ($our ?? $their ?? $known)['template_id'],
                        'ours' => $our['assignment_version'] ?? null, 'theirs' => isset($their) ? (int) $their['assignment_version'] : null];
                }
            }
            $isMatched = $differences === [] && $ours !== [];
            $connection->update(['reconciled_at' => $isMatched ? now() : null]);

            return ClassificationReconciliation::withoutWorkspaceScope()->create(['workspace_id' => $receiver->workspace_id, 'connection_id' => $connection->id,
                'tree_version' => $tree, 'links' => count($ours), 'is_matched' => $isMatched, 'differences' => $differences]);
        });
    }

    /** @return array<string, array{link_id: string, template_id: int, assignment_version: int, category_id: string|null}> our last fact of every open link */
    public function ours(ClassificationReceiver $receiver): array
    {
        $links = ClassificationLink::withoutWorkspaceScope()->where('receiver_id', $receiver->id)->where('is_open', true)->orderBy('template_id')->get();
        $last = ProductCategoryVersion::withoutWorkspaceScope()->whereIn('product_id', $links->pluck('product_id'))->groupBy('product_id')->selectRaw('product_id, max(version) as last_version');
        $facts = ProductCategoryVersion::withoutWorkspaceScope()->joinSub($last, 'latest', static fn ($join) => $join->on('latest.product_id', '=', 'product_category_versions.product_id')
            ->on('latest.last_version', '=', 'product_category_versions.version'))->get('product_category_versions.*')->keyBy('product_id');

        return $links->mapWithKeys(static fn (ClassificationLink $link): array => [(string) $link->id => ['link_id' => (string) $link->id, 'template_id' => $link->template_id,
            'assignment_version' => $facts[$link->product_id]->version, 'category_id' => $facts[$link->product_id]->category_public_id]])->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function repeated(array $rows, string $where): array
    {
        $result = [];
        foreach (['link_id', 'template_id'] as $column) {
            foreach (array_filter(array_count_values(array_map(strval(...), array_column($rows, $column))), static fn (int $count): bool => $count > 1) as $value => $count) {
                $result[] = ['kind' => 'repeated', 'list' => $where, $column => (string) $value];
            }
        }

        return $result;
    }
}
