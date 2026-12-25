<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Models\SyncConfiguration;
use App\Support\Sync\Exceptions\ConnectorExecutionConfigurationValidationException;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ReusesSyncPreviewResults;
use App\Support\Sync\Preview\SyncPreviewConfigurationReadinessPort;
use App\Support\Sync\Preview\SyncPreviewConnectorCapability;
use App\Support\Sync\Preview\SyncPreviewPlanResult;

final class AdobeProductExportPreviewCapability implements ReusesSyncPreviewResults, SyncPreviewConfigurationReadinessPort, SyncPreviewConnectorCapability
{
    /** @var array<int, string> by attribute set, for the current run */
    private array $contextSignatures = [];

    private ?AdobeProductExportPreviewRunContext $signedContext = null;

    public function __construct(
        private readonly AdobeProductExportRunMetadataPreparer $metadataPreparer,
        private readonly AdobeStoreConfigReader $storeConfigReader,
        private readonly AdobeProductExportPreviewPlanner $planner,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function prepareRun(
        string $workspaceId,
        string $connectorAccountId,
        array $snapshot,
    ): AdobeProductExportPreviewRunContext {
        $storeCommerceConfig = $this->storeConfigReader->readStoreCommerceConfig($workspaceId, $connectorAccountId);

        return new AdobeProductExportPreviewRunContext(
            metadata: $this->metadataPreparer->prepareMetadata(
                $workspaceId,
                $connectorAccountId,
                $snapshot,
            ),
            workspaceId: $workspaceId,
            connectorAccountId: $connectorAccountId,
            storeCommerceConfig: $storeCommerceConfig,
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function planProduct(
        ProductExecutionAggregate $aggregate,
        array $snapshot,
        object $runContext,
    ): SyncPreviewPlanResult {
        if (! $runContext instanceof AdobeProductExportPreviewRunContext) {
            throw new \InvalidArgumentException('Adobe product export preview requires AdobeProductExportPreviewRunContext run context.');
        }

        return $this->planner->plan($aggregate, $snapshot, $runContext);
    }

    public function contextSignature(object $runContext, ?array $classification): string
    {
        if (! $runContext instanceof AdobeProductExportPreviewRunContext) {
            throw new \InvalidArgumentException('Adobe product export preview requires AdobeProductExportPreviewRunContext run context.');
        }

        if ($this->signedContext !== $runContext) {
            $this->signedContext = $runContext;
            $this->contextSignatures = [];
        }

        $setId = (int) ($classification['provider_attribute_set_id'] ?? 0);

        // Another set in the channel changes nothing for the products of this one.
        return $this->contextSignatures[$setId] ??= sha1(serialize([
            $runContext->storeCommerceConfig,
            $runContext->metadata->attributeSets,
            $setId === 0 ? $runContext->metadata->attributes : $runContext->metadata->forAttributeSetId($setId)->attributes,
        ]));
    }

    public function isReady(SyncConfiguration $configuration): bool
    {
        try {
            AdobeProductExportExecutionConfiguration::fromPayload(
                $configuration->connectorExecutionConfiguration()->payload(),
            );

            return true;
        } catch (ConnectorExecutionConfigurationValidationException) {
            return false;
        }
    }
}
