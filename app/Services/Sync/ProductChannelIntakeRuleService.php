<?php

namespace App\Services\Sync;

use App\Enums\AdobeProductsExportRunStartResult;
use App\Enums\ProductChannelIntakeMode;
use App\Enums\ProductLifecycleStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncConfigurationProductExclusion;
use App\Models\SyncConfigurationProductSelection;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Sync\ProductChannel\ProductChannelIntakeRule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * New products enter a channel by the rule its owner switched on (ADR-096). It adds in batches and starts one
 * readiness check per batch, because every change of the products of a channel makes the last check outdated.
 * It never transfers anything to the channel.
 */
final class ProductChannelIntakeRuleService
{
    public const int BATCH = 500;

    public function __construct(
        private readonly ProductChannelSelectionService $selectionService,
        private readonly AdobeProductsExportRunStarter $runStarter,
    ) {}

    public function ruleFor(SyncConfiguration $configuration): ProductChannelIntakeRule
    {
        return ProductChannelIntakeRule::fromPayload($configuration->new_products_rule);
    }

    /**
     * @param  list<int>  $categoryIds
     * @param  list<string>  $brandIds
     */
    public function save(
        User $actor,
        Workspace $workspace,
        string $configurationId,
        ProductChannelIntakeMode $mode,
        array $categoryIds = [],
        array $brandIds = [],
    ): ProductChannelIntakeRule {
        if (! $this->selectionService->canManage($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if ($mode === ProductChannelIntakeMode::Conditions) {
            $categoryIds = array_map('intval', $this->existingIds(Category::withoutWorkspaceScope(), $workspace, $categoryIds));
            $brandIds = $this->existingIds(Brand::withoutWorkspaceScope(), $workspace, $brandIds);

            if ($categoryIds === [] && $brandIds === []) {
                throw ValidationException::withMessages([
                    'category_ids' => __('product_channels.workbench.new_products.conditions_required'),
                ]);
            }
        } else {
            $categoryIds = $brandIds = [];
        }

        return DB::transaction(function () use ($actor, $workspace, $configurationId, $mode, $categoryIds, $brandIds): ProductChannelIntakeRule {
            $configuration = SyncConfiguration::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereKey($configurationId)
                ->lockForUpdate()
                ->firstOrFail();
            $previous = $this->ruleFor($configuration);

            $rule = new ProductChannelIntakeRule(
                mode: $mode,
                categoryIds: $categoryIds,
                brandIds: $brandIds,
                // "New" is what appears after the rule was switched on. Products that existed before are added by hand.
                afterProductId: $previous->isAutomatic()
                    ? $previous->afterProductId
                    : (int) Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->max('id'),
                setByUserId: (int) $actor->id,
                checkPending: $previous->checkPending,
            );

            $configuration->new_products_rule = $rule->payload();
            $configuration->save();

            return $rule;
        });
    }

    public function waitingProducts(SyncConfiguration $configuration): Builder
    {
        $rule = $this->ruleFor($configuration);
        $query = Product::withoutWorkspaceScope()->where('workspace_id', $configuration->workspace_id);

        if (! $rule->isAutomatic()) {
            return $query->whereRaw('1 = 0');
        }

        $inChannel = static fn (string $model): Builder => $model::withoutWorkspaceScope()
            ->select('product_id')
            ->where('workspace_id', $configuration->workspace_id)
            ->where('sync_configuration_id', $configuration->id);

        return $query
            ->where('id', '>', $rule->afterProductId)
            ->where('lifecycle_status', '!=', ProductLifecycleStatus::Archived->value)
            ->whereNotIn('id', $inChannel(SyncConfigurationProductSelection::class))
            ->whereNotIn('id', $inChannel(SyncConfigurationProductExclusion::class))
            ->when($rule->categoryIds !== [], fn (Builder $inner) => $inner
                ->whereIn('category_id', $this->withSubcategories($configuration->workspace_id, $rule->categoryIds)))
            ->when($rule->brandIds !== [], fn (Builder $inner) => $inner->whereIn('brand_id', $rule->brandIds))
            ->orderBy('id');
    }

    /**
     * Adds one batch and starts one check for it. The rest waits for the next run.
     *
     * @return array{added: int, check_started: bool}
     */
    public function run(SyncConfiguration $configuration): array
    {
        $nothing = ['added' => 0, 'check_started' => false];
        $rule = $this->ruleFor($configuration);
        $workspace = $configuration->workspace;
        // The rule acts with the rights of the person who switched it on, checked again at every run.
        $actor = $rule->setByUserId !== null ? User::query()->find($rule->setByUserId) : null;

        if (! $workspace instanceof Workspace
            || ! $actor instanceof User
            || ! $actor->is_active
            || ! $this->selectionService->canManage($actor, $workspace)) {
            return $nothing;
        }

        $productIds = $this->waitingProducts($configuration)->limit(self::BATCH)->pluck('id')->all();

        if ($productIds === [] && ! $rule->checkPending) {
            return $nothing;
        }

        if ($productIds !== []) {
            $this->selectionService->add($actor, $workspace, (string) $configuration->id, $productIds);
        }

        $checkStarted = $this->startCheck($actor, $workspace, $configuration);
        $this->rememberPendingCheck($configuration, ! $checkStarted);

        return ['added' => count($productIds), 'check_started' => $checkStarted];
    }

    /** Another check may be running. The next run then starts the check these products still need. */
    private function rememberPendingCheck(SyncConfiguration $configuration, bool $isPending): void
    {
        DB::transaction(function () use ($configuration, $isPending): void {
            $locked = SyncConfiguration::withoutWorkspaceScope()->whereKey($configuration->id)->lockForUpdate()->first();

            if ($locked === null || $locked->new_products_rule === null) {
                return;
            }

            $locked->new_products_rule = [...$locked->new_products_rule, 'check_pending' => $isPending];
            $locked->save();
        });
    }

    private function startCheck(User $actor, Workspace $workspace, SyncConfiguration $configuration): bool
    {
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->with('connectorDefinition')
            ->find($configuration->connector_account_id);

        if ($account?->connectorDefinition?->code !== 'adobe_commerce') {
            return false;
        }

        try {
            return $this->runStarter->startPreview($actor, $workspace, (string) $account->id, onlyChanged: true) === AdobeProductsExportRunStartResult::Started;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int|string>
     */
    private function existingIds(Builder $query, Workspace $workspace, array $ids): array
    {
        return $ids === [] ? [] : $query
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * @param  list<int>  $categoryIds
     * @return list<int>
     */
    public function withSubcategories(string $workspaceId, array $categoryIds): array
    {
        $childrenByParent = Category::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereNotNull('parent_id')
            ->get(['id', 'parent_id'])
            ->groupBy('parent_id');
        $found = [];
        $queue = $categoryIds;

        while ($queue !== []) {
            $id = array_shift($queue);

            if (isset($found[$id])) {
                continue;
            }

            $found[$id] = true;
            array_push($queue, ...$childrenByParent->get($id, collect())->pluck('id')->map(static fn ($child): int => (int) $child)->all());
        }

        return array_keys($found);
    }
}
