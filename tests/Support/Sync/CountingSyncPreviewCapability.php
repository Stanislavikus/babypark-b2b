<?php

namespace Tests\Support\Sync;

use App\Enums\SyncPreviewOutcome;
use App\Models\SyncConfiguration;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ReusesSyncPreviewResults;
use App\Support\Sync\Preview\SyncPreviewConfigurationReadinessPort;
use App\Support\Sync\Preview\SyncPreviewConnectorCapability;
use App\Support\Sync\Preview\SyncPreviewPlanResult;

/** Remembers which products it was asked about. */
final class CountingSyncPreviewCapability implements ReusesSyncPreviewResults, SyncPreviewConfigurationReadinessPort, SyncPreviewConnectorCapability
{
    /** @var list<int> */
    public array $plannedProductIds = [];

    public string $context = 'store';

    public int $storeReads = 0;

    public bool $storeAnswers = true;

    public SyncPreviewOutcome $outcome = SyncPreviewOutcome::Ready;

    public function prepareRun(string $workspaceId, string $connectorAccountId, array $snapshot): object
    {
        $this->storeReads++;

        if (! $this->storeAnswers) {
            throw new \RuntimeException('The store does not answer.');
        }

        return new \stdClass;
    }

    public function planProduct(ProductExecutionAggregate $aggregate, array $snapshot, object $runContext): SyncPreviewPlanResult
    {
        $this->plannedProductIds[] = (int) $aggregate->productId;

        return new SyncPreviewPlanResult(outcome: $this->outcome, findings: [], connectorPlan: null);
    }

    public function contextSignature(object $runContext, ?array $classification): string
    {
        return sha1($this->context);
    }

    public function isReady(SyncConfiguration $configuration): bool
    {
        return true;
    }

    /** @return list<int> asked about since the last call */
    public function takePlanned(): array
    {
        $planned = $this->plannedProductIds;
        $this->plannedProductIds = [];

        return $planned;
    }
}
