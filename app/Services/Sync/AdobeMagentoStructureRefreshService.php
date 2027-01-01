<?php

namespace App\Services\Sync;

use App\Enums\ConnectorStructureRefreshRunStatus;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\ConnectorAccount;
use App\Models\ConnectorStructureRefreshRun;
use App\Services\Connectors\AdobeProductAttributeStructureReconciler;
use App\Services\Connectors\AdobeProductCategoryCatalogueReconciler;
use App\Services\Connectors\ConnectedAttributeSetsRefresher;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogCategoryCatalogueReader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

final class AdobeMagentoStructureRefreshService
{
    public function __construct(
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeConnectorAccountTargetSnapshotResolver $targetResolver,
        private readonly AdobeRemoteCatalogCategoryCatalogueReader $categoryCatalogueReader,
        private readonly AdobeProductCategoryCatalogueReconciler $categoryCatalogueReconciler,
        private readonly AdobeProductAttributeStructureReconciler $attributeStructureReconciler,
        private readonly AdobeMagentoStructureRefreshReadService $refreshReadService,
        private readonly ConnectedAttributeSetsRefresher $connectedSets,
    ) {}

    public function refresh(ConnectorAccount $account): ConnectorStructureRefreshRun
    {
        $this->refreshReadService->failStaleRunningRuns($account);

        $started = microtime(true);
        $before = $this->captureInventory($account);

        $run = ConnectorStructureRefreshRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'started_at' => now(),
            'status' => ConnectorStructureRefreshRunStatus::Running,
        ]);

        try {
            $account = ConnectorAccount::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->whereKey($account->id)
                ->firstOrFail();

            $context = $this->contextFactory->create((string) $account->workspace_id, (string) $account->id);
            $target = $this->targetResolver->resolve($account);

            $catalogue = $this->categoryCatalogueReader->readCatalogue($context);
            $this->categoryCatalogueReconciler->reconcile($account, $target, $catalogue);

            $this->attributeStructureReconciler->reconcile(
                (string) $account->workspace_id,
                (string) $account->id,
            );

            $this->connectedSets->refresh($account);
            $this->connectedSets->readNewAttributes($account);

            $after = $this->captureInventory($account);
            $diff = $this->diffInventory($before, $after);

            $run->fill([
                'finished_at' => now(),
                'status' => ConnectorStructureRefreshRunStatus::Success,
                'diff_counts' => $diff,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ])->save();

            return $run;
        } catch (Throwable $exception) {
            report($exception);

            $run->fill([
                'finished_at' => now(),
                'status' => ConnectorStructureRefreshRunStatus::Failed,
                'error_message' => $exception->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ])->save();

            return $run;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function captureInventory(ConnectorAccount $account): array
    {
        $scope = [
            'workspace_id' => (string) $account->workspace_id,
            'connector_account_id' => (string) $account->id,
        ];

        $categories = AdobeProductCategory::withoutWorkspaceScope()
            ->where($scope)
            ->get(['external_category_id', 'name', 'missing_since', 'first_seen_at', 'last_seen_at']);

        $sets = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where($scope)
            ->get(['id', 'provider_attribute_set_id', 'name', 'missing_since', 'first_seen_at', 'last_seen_at']);

        $attributes = AdobeProductAttributeLineage::withoutWorkspaceScope()
            ->where($scope)
            ->get(['id', 'provider_attribute_id', 'last_external_field_key', 'missing_since', 'first_seen_at', 'last_seen_at']);

        $options = AdobeProductAttributeOptionLineage::withoutWorkspaceScope()
            ->where($scope)
            ->get(['id', 'provider_option_id', 'adobe_product_attribute_lineage_id', 'missing_since', 'first_seen_at', 'last_seen_at']);

        return [
            'categories' => $this->indexRows($categories, 'external_category_id'),
            'attribute_sets' => $this->indexRows($sets, 'id'),
            'attributes' => $this->indexRows($attributes, 'id'),
            'options' => $this->indexRows($options, 'id'),
        ];
    }

    /**
     * @param  iterable<int, Model>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function indexRows(iterable $rows, string $key): array
    {
        $indexed = [];

        foreach ($rows as $row) {
            $indexed[(string) $row->getAttribute($key)] = [
                'missing_since' => $row->missing_since?->toIso8601String(),
                'first_seen_at' => $row->first_seen_at?->toIso8601String(),
                'last_seen_at' => $row->last_seen_at?->toIso8601String(),
                'name' => $row->getAttribute('name') ?? $row->getAttribute('last_external_field_key'),
            ];
        }

        return $indexed;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{new: int, missing: int, changed: int}>
     */
    private function diffInventory(array $before, array $after): array
    {
        $result = [];

        foreach (['categories', 'attribute_sets', 'attributes', 'options'] as $bucket) {
            $result[$bucket] = $this->diffBucket(
                is_array($before[$bucket] ?? null) ? $before[$bucket] : [],
                is_array($after[$bucket] ?? null) ? $after[$bucket] : [],
            );
        }

        return $result;
    }

    /**
     * @param  array<string, array<string, mixed>>  $before
     * @param  array<string, array<string, mixed>>  $after
     * @return array{new: int, missing: int, changed: int}
     */
    private function diffBucket(array $before, array $after): array
    {
        $new = 0;
        $missing = 0;
        $changed = 0;

        foreach ($after as $id => $row) {
            if (! isset($before[$id])) {
                $new++;

                continue;
            }

            if (($before[$id]['missing_since'] ?? null) === null && ($row['missing_since'] ?? null) !== null) {
                $missing++;

                continue;
            }

            if (($before[$id]['missing_since'] ?? null) !== null && ($row['missing_since'] ?? null) === null) {
                $changed++;

                continue;
            }

            if (($before[$id]['name'] ?? null) !== ($row['name'] ?? null)) {
                $changed++;
            }
        }

        return compact('new', 'missing', 'changed');
    }
}
