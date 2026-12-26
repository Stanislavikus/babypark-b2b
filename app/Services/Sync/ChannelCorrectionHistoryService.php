<?php

namespace App\Services\Sync;

use App\Enums\ChannelCorrectionField;
use App\Enums\ChannelCorrectionKind;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetOverride;
use App\Models\AdobeProductCategory;
use App\Models\AdobeProductCategoryOverride;
use App\Models\ChannelCorrection;
use App\Models\ChannelCorrectionChange;
use App\Models\ChannelProposalRejection;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Sync\Exceptions\AdobeProductClassificationException;
use App\Support\Workspace\WorkspacePermissions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a mass correction changed in a channel, and how to take it back (ADR-103).
 * It compares the decisions before and after the writing, so it holds what really changed whoever wrote it.
 * A value that somebody changed later is never overwritten by an undo.
 */
final class ChannelCorrectionHistoryService
{
    private const int CHUNK = 500;

    public function __construct(
        private readonly WorkspaceAuthorization $authorization,
        private readonly AdobeProductClassificationMutationService $classificationMutationService,
        private readonly ConnectorCategoryMappingMutationService $categoryMappingMutationService,
    ) {}

    public function begin(User $actor, Workspace $workspace, ConnectorAccount $account, ChannelCorrectionKind $kind): ChannelCorrection
    {
        if (! $this->authorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return ChannelCorrection::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'user_id' => $actor->id,
            'kind' => $kind,
        ]);
    }

    /**
     * @template T
     *
     * @param  list<int>  $productIds
     * @param  list<int>  $categoryIds  categories whose rule the writing may change
     * @param  Closure(): T  $write
     * @param  array<int, array<string, string>>  $reasons  by product and field
     * @return T
     */
    public function track(ChannelCorrection $correction, array $productIds, array $categoryIds, Closure $write, array $reasons = []): mixed
    {
        return DB::transaction(function () use ($correction, $productIds, $categoryIds, $write, $reasons): mixed {
            $before = $this->state($correction, $productIds, $categoryIds);
            $result = $write();
            $after = $this->state($correction, $productIds, $categoryIds);
            $labels = $this->labels($correction, [$before, $after]);
            $checks = $this->lastChecks($correction, $productIds);
            $checksOfRules = $this->lastChecksByCategory($correction, $categoryIds);
            $rows = [];
            $now = now();

            foreach ($after as $field => $values) {
                foreach ($values as $id => $value) {
                    if ($value === $before[$field][$id]) {
                        continue;
                    }

                    $isRule = $field === ChannelCorrectionField::Rule->value;
                    $rows[] = [
                        'id' => (string) Str::uuid(),
                        'workspace_id' => $correction->workspace_id,
                        'channel_correction_id' => $correction->id,
                        'product_id' => $isRule ? null : $id,
                        'category_id' => $isRule ? $id : null,
                        'field' => $field,
                        'before' => $before[$field][$id] === null ? null : json_encode($before[$field][$id], JSON_THROW_ON_ERROR),
                        'after' => $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR),
                        'before_label' => $this->label($field, $before[$field][$id], $labels),
                        'after_label' => $this->label($field, $value, $labels),
                        'reason' => $reasons[$id][$field] ?? null,
                        'outcome_before' => $isRule ? null : ($checks[$id]['outcome'] ?? null),
                        'lost_fields_before' => $isRule ? null : ($checks[$id]['lost'] ?? null),
                        // A rule changes products that have no row of their own.
                        'checks_before' => $isRule ? json_encode($checksOfRules[$id] ?? [], JSON_THROW_ON_ERROR) : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                ChannelCorrectionChange::withoutWorkspaceScope()->insert($chunk);
            }

            return $result;
        });
    }

    /** @return ?ChannelCorrection null when nothing has changed */
    public function finish(ChannelCorrection $correction, int $productsCount, int $problemsCount): ?ChannelCorrection
    {
        if (! ChannelCorrectionChange::withoutWorkspaceScope()->where('channel_correction_id', $correction->id)->exists()) {
            $correction->delete();

            return null;
        }

        $correction->update(['products_count' => $productsCount, 'problems_count' => $problemsCount]);

        return $correction;
    }

    /**
     * @param  ?list<string>  $changeIds  null = the whole correction
     * @return array{undone: int, kept: int} kept = changed by somebody later, or the old value does not exist any more
     */
    public function undo(User $actor, Workspace $workspace, ChannelCorrection $correction, ?array $changeIds = null): array
    {
        if ((string) $correction->workspace_id !== (string) $workspace->id
            || ! $this->authorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($correction->connector_account_id)
            ->with('connectorDefinition')
            ->firstOrFail();
        $ids = $this->openChanges($correction)
            ->when($changeIds !== null, fn ($query) => $query->whereIn('id', $changeIds))
            ->orderBy('id')
            ->pluck('id');
        $undone = 0;

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $undone += DB::transaction(function () use ($actor, $workspace, $account, $correction, $chunk): int {
                $changes = $this->openChanges($correction)->whereIn('id', $chunk)->with(['product', 'category'])->orderBy('id')->lockForUpdate()->get();
                $current = $this->state(
                    $correction,
                    $changes->pluck('product_id')->filter()->unique()->values()->all(),
                    $changes->pluck('category_id')->filter()->unique()->values()->all(),
                );
                $done = $changes->filter(
                    fn (ChannelCorrectionChange $change): bool => $this->restore($actor, $workspace, $account, $change, $current),
                );

                ChannelCorrectionChange::withoutWorkspaceScope()->whereIn('id', $done->modelKeys())->update([
                    'undone_at' => now(),
                    'undone_by_user_id' => $actor->id,
                ]);

                return $done->count();
            });
        }

        if (! $this->openChanges($correction)->exists()) {
            $correction->update(['undone_at' => now()]);
        }

        return ['undone' => $undone, 'kept' => $ids->count() - $undone];
    }

    /**
     * How the products of a correction look in a check started after it.
     *
     * @return ?array{ready: int, worse: list<int>} null while there is no such check
     */
    public function resultAfterCheck(ChannelCorrection $correction): ?array
    {
        $run = $this->lastCompletedCheck($correction);

        if ($run === null || $run->created_at < $correction->created_at) {
            return null;
        }

        $rank = [SyncPreviewOutcome::Ready->value => 0, SyncPreviewOutcome::Warning->value => 1, SyncPreviewOutcome::Blocked->value => 2];
        $before = [];

        foreach ($this->openChanges($correction)->whereNotNull('category_id')->get(['id', 'checks_before']) as $rule) {
            $before += $rule->checks_before ?? [];
        }

        foreach ($this->openChanges($correction)->whereNotNull('product_id')->toBase()->get(['product_id', 'outcome_before', 'lost_fields_before']) as $row) {
            if ($row->outcome_before !== null) {
                $before[(int) $row->product_id] = ['outcome' => $row->outcome_before, 'lost' => (int) $row->lost_fields_before];
            }
        }

        ksort($before);
        $ready = 0;
        $worse = [];

        foreach (array_chunk($before, self::CHUNK, true) as $chunk) {
            $checks = $this->checksOf($correction, $run, array_keys($chunk));

            foreach ($chunk as $productId => $then) {
                $now = $checks[$productId] ?? null;

                if ($now === null) {
                    continue;
                }

                if ($rank[$now['outcome']] > $rank[$then['outcome']] || $now['lost'] > $then['lost']) {
                    $worse[] = $productId;
                } elseif ($then['outcome'] === SyncPreviewOutcome::Blocked->value && $now['outcome'] !== SyncPreviewOutcome::Blocked->value) {
                    $ready++;
                }
            }
        }

        return ['ready' => $ready, 'worse' => $worse];
    }

    private function openChanges(ChannelCorrection $correction)
    {
        return ChannelCorrectionChange::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->where('channel_correction_id', $correction->id)
            ->whereNull('undone_at');
    }

    /** @param  array<string, array<int, mixed>>  $current */
    private function restore(User $actor, Workspace $workspace, ConnectorAccount $account, ChannelCorrectionChange $change, array $current): bool
    {
        $field = $change->field;
        $now = $current[$field->value][(int) ($change->product_id ?? $change->category_id)] ?? null;

        // MySQL returns the keys of a stored value in its own order. For a rejection there can be nothing newer.
        if ($field !== ChannelCorrectionField::Rejection && $now != $change->after) {
            return false;
        }

        try {
            match ($field) {
                ChannelCorrectionField::Category => $change->before === null
                    ? $this->classificationMutationService->resetProductCategoryOverrides($actor, $workspace, $account, $change->product)
                    : $this->classificationMutationService->replaceProductCategoryOverrides($actor, $workspace, $account, $change->product, $change->before),
                ChannelCorrectionField::AttributeSet => $change->before === null
                    ? $this->classificationMutationService->resetProductAttributeSetOverride($actor, $workspace, $account, $change->product)
                    : $this->classificationMutationService->setProductAttributeSetOverride($actor, $workspace, $account, $change->product, $this->attributeSet($account, $change->before[0])),
                ChannelCorrectionField::Rule => $change->before === null
                    ? $this->categoryMappingMutationService->clear($actor, $workspace, $account, (int) $change->category_id)
                    : $this->categoryMappingMutationService->save($actor, $workspace, $account, (int) $change->category_id, $change->before['category'], $change->before['set']),
                ChannelCorrectionField::Rejection => $this->rejections($account->workspace_id, (string) $account->id, [(int) $change->product_id])
                    ->get()
                    ->filter(fn (ChannelProposalRejection $rejection): bool => in_array(
                        $this->rejectionKey($rejection),
                        array_diff($change->after ?? [], $change->before ?? []),
                        true,
                    ))
                    ->each->delete(),
            };
        } catch (AdobeProductClassificationException|ValidationException) {
            return false;
        }

        return true;
    }

    private function attributeSet(ConnectorAccount $account, string $id): AdobeProductAttributeSet
    {
        return AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->find($id) ?? throw AdobeProductClassificationException::attributeSetUnavailable();
    }

    /**
     * Decisions of people about products and categories. What a rule answers is not a decision about a product.
     *
     * @param  list<int>  $productIds
     * @param  list<int>  $categoryIds
     * @return array<string, array<int, mixed>> by field and product or category
     */
    private function state(ChannelCorrection $correction, array $productIds, array $categoryIds): array
    {
        $ofChannel = fn (string $model) => $model::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->where('connector_account_id', $correction->connector_account_id);
        $products = array_fill_keys($productIds, null);
        $categories = $sets = $rejections = $products;
        $rules = array_fill_keys($categoryIds, null);

        foreach ($productIds === [] ? [] : $ofChannel(AdobeProductCategoryOverride::class)->whereIntegerInRaw('product_id', $productIds)->orderBy('external_category_id')->get() as $override) {
            $categories[(int) $override->product_id][] = (string) $override->external_category_id;
        }

        foreach ($productIds === [] ? [] : $ofChannel(AdobeProductAttributeSetOverride::class)->whereIntegerInRaw('product_id', $productIds)->get() as $override) {
            $sets[(int) $override->product_id] = [(string) $override->adobe_product_attribute_set_id];
        }

        foreach ($productIds === [] ? [] : $this->rejections($correction->workspace_id, $correction->connector_account_id, $productIds)->get() as $rejection) {
            $rejections[(int) $rejection->product_id][] = $this->rejectionKey($rejection);
        }

        foreach ($categoryIds === [] ? [] : $ofChannel(ConnectorCategoryMapping::class)->whereIn('category_id', $categoryIds)->get() as $mapping) {
            $rules[(int) $mapping->category_id] = [
                'category' => (string) $mapping->external_category_id,
                'set' => $mapping->adobe_product_attribute_set_id,
            ];
        }

        return [
            ChannelCorrectionField::Rule->value => $rules,
            ChannelCorrectionField::Category->value => $categories,
            ChannelCorrectionField::AttributeSet->value => $sets,
            ChannelCorrectionField::Rejection->value => $rejections,
        ];
    }

    /** @param  list<int>  $productIds */
    private function rejections(string $workspaceId, string $accountId, array $productIds)
    {
        return ChannelProposalRejection::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('connector_account_id', $accountId)
            ->whereIntegerInRaw('product_id', $productIds)
            ->orderBy('field')
            ->orderBy('proposed_value');
    }

    private function rejectionKey(ChannelProposalRejection $rejection): string
    {
        return $rejection->field.':'.$rejection->proposed_value;
    }

    /**
     * Names as they are now: later the store may have none for them.
     *
     * @param  list<array<string, array<int, mixed>>>  $states
     * @return array{category: array<string, string>, attribute_set: array<string, string>}
     */
    private function labels(ChannelCorrection $correction, array $states): array
    {
        $categoryIds = $setIds = [];

        foreach ($states as $state) {
            foreach ($state[ChannelCorrectionField::Category->value] as $ids) {
                array_push($categoryIds, ...($ids ?? []));
            }

            foreach ($state[ChannelCorrectionField::AttributeSet->value] as $ids) {
                array_push($setIds, ...($ids ?? []));
            }

            foreach (array_filter($state[ChannelCorrectionField::Rule->value]) as $rule) {
                $categoryIds[] = $rule['category'];
                $setIds[] = $rule['set'];
            }

            foreach ($state[ChannelCorrectionField::Rejection->value] as $keys) {
                foreach ($keys ?? [] as $key) {
                    [$field, $value] = explode(':', $key, 2);
                    $field === ChannelCorrectionField::Category->value ? $categoryIds[] = $value : $setIds[] = $value;
                }
            }
        }

        $ofChannel = fn (string $model, string $column, array $ids) => $model::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->where('connector_account_id', $correction->connector_account_id)
            ->whereIn($column, array_values(array_unique(array_filter($ids))))
            ->get();

        return [
            'category' => $ofChannel(AdobeProductCategory::class, 'external_category_id', $categoryIds)
                ->mapWithKeys(static fn (AdobeProductCategory $category): array => [
                    (string) $category->external_category_id => (string) ($category->breadcrumb ?: $category->name ?: $category->external_category_id),
                ])->all(),
            'attribute_set' => $ofChannel(AdobeProductAttributeSet::class, 'id', $setIds)
                ->mapWithKeys(static fn (AdobeProductAttributeSet $set): array => [(string) $set->id => (string) $set->name])->all(),
        ];
    }

    /** @param  array{category: array<string, string>, attribute_set: array<string, string>}  $labels */
    private function label(string $field, ?array $value, array $labels): ?string
    {
        if ($value === null) {
            return null;
        }

        return implode(', ', match ($field) {
            ChannelCorrectionField::Rule->value => array_filter([
                $labels['category'][$value['category']] ?? $value['category'],
                $value['set'] === null ? null : ($labels['attribute_set'][$value['set']] ?? $value['set']),
            ]),
            ChannelCorrectionField::Rejection->value => array_map(static function (string $key) use ($labels): string {
                [$kind, $id] = explode(':', $key, 2);

                return $labels[$kind][$id] ?? $id;
            }, $value),
            default => array_map(static fn (string $id): string => $labels[$field][$id] ?? $id, $value),
        });
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array{outcome: string, lost: int}>
     */
    private function lastChecks(ChannelCorrection $correction, array $productIds): array
    {
        $run = $productIds === [] ? null : $this->lastCompletedCheck($correction);

        return $run === null ? [] : $this->checksOf($correction, $run, $productIds);
    }

    /**
     * @param  list<int>  $categoryIds
     * @return array<int, array<int, array{outcome: string, lost: int}>> by category and product
     */
    private function lastChecksByCategory(ChannelCorrection $correction, array $categoryIds): array
    {
        $products = $categoryIds === [] ? collect() : Product::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->whereIn('category_id', $categoryIds)
            ->pluck('category_id', 'id');
        $checks = [];

        foreach ($products->chunk(self::CHUNK) as $chunk) {
            foreach ($this->lastChecks($correction, $chunk->keys()->all()) as $productId => $check) {
                $checks[(int) $chunk[$productId]][$productId] = $check;
            }
        }

        return $checks;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array{outcome: string, lost: int}> lost = mapped fields that the set of the product does not have
     */
    private function checksOf(ChannelCorrection $correction, SyncRun $run, array $productIds): array
    {
        return SyncRunItem::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->where('sync_run_id', $run->id)
            ->whereIntegerInRaw('product_id', $productIds)
            ->get()
            ->mapWithKeys(static fn (SyncRunItem $item): array => [(int) $item->product_id => [
                'outcome' => $item->previewOutcome()->value,
                'lost' => count(array_filter(
                    $item->findings ?? [],
                    static fn (mixed $finding): bool => is_array($finding) && ($finding['code'] ?? null) === SyncPreviewFindingCode::MappedFieldAbsentFromSelectedSet->value,
                )),
            ]])
            ->all();
    }

    private function lastCompletedCheck(ChannelCorrection $correction): ?SyncRun
    {
        return SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->whereIn('sync_configuration_id', SyncConfiguration::withoutWorkspaceScope()
                ->select('id')
                ->where('workspace_id', $correction->workspace_id)
                ->where('connector_account_id', $correction->connector_account_id))
            ->where('mode', SyncRunMode::Preview)
            ->where('semantic_operation', SyncSemanticOperation::Export)
            ->where('status', SyncRunStatus::Completed)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->first();
    }
}
