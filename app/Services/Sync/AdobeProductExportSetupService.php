<?php

namespace App\Services\Sync;

use App\Models\ConnectorAccount;
use App\Models\SyncConfiguration;
use App\Services\Localization\ContentLocaleResolver;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionConfiguration;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportMetadataReader;
use App\Support\Sync\ConnectorExecutionConfiguration;
use App\Support\Sync\Exceptions\ConnectorExecutionConfigurationValidationException;
use Illuminate\Support\Facades\DB;

final class AdobeProductExportSetupService
{
    public function __construct(
        private readonly SyncConfigurationReachabilityService $reachabilityService,
        private readonly AdobeProductExportMetadataReader $metadataReader,
        private readonly SyncConfigurationService $configurationService,
        private readonly ContentLocaleResolver $contentLocales,
    ) {}

    public function ensureProductsExportConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        $configuration = $this->reachabilityService->ensureProductsExportConfiguration($account);

        if ($this->hasConfiguredAttributeSet($configuration)) {
            return $configuration->refresh();
        }

        $preferredAttributeSetId = $this->resolvePreferredAttributeSetId($configuration);

        $metadata = $this->metadataReader->read(
            $account->workspace_id,
            $account->id,
            $preferredAttributeSetId,
        );

        if (! $this->selectedAttributeSetExists($metadata)) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload(
                'Configured Adobe attribute_set_id does not exist in the connected store.',
            );
        }

        $adobeConfiguration = AdobeProductExportExecutionConfiguration::fromPayload([
            'attribute_set_id' => $metadata->selectedAttributeSetId,
        ]);

        return DB::transaction(function () use ($account, $configuration, $adobeConfiguration): SyncConfiguration {
            $locked = SyncConfiguration::withoutWorkspaceScope()
                ->where('id', $configuration->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->hasConfiguredAttributeSet($locked)) {
                return $locked;
            }

            return $this->configurationService->updateConnectorExecutionConfiguration(
                $account,
                $locked->id,
                ConnectorExecutionConfiguration::fromPayload([
                    ...$locked->connectorExecutionConfiguration()->payload(),
                    ...$adobeConfiguration->toPayload(),
                ]),
            );
        });
    }

    public function listAvailableAttributeSets(ConnectorAccount $account): array
    {
        return $this->metadataReader->listAttributeSets(
            $account->workspace_id,
            $account->id,
        );
    }

    public function validateAttributeSetSelection(ConnectorAccount $account, int $attributeSetId): void
    {
        $this->assertPositiveAttributeSetId($attributeSetId);

        $attributeSets = $this->metadataReader->listAttributeSets(
            $account->workspace_id,
            $account->id,
        );

        if (! $this->attributeSetExistsInCatalogue($attributeSets, $attributeSetId)) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload(
                'Configured Adobe attribute_set_id does not exist in the connected store.',
            );
        }
    }

    public function persistValidatedAttributeSet(ConnectorAccount $account, int $attributeSetId): SyncConfiguration
    {
        $this->assertPositiveAttributeSetId($attributeSetId);

        $adobeConfiguration = AdobeProductExportExecutionConfiguration::fromPayload([
            'attribute_set_id' => $attributeSetId,
        ]);

        return DB::transaction(function () use ($account, $adobeConfiguration): SyncConfiguration {
            $configuration = $this->reachabilityService->ensureProductsExportConfiguration($account);

            $locked = SyncConfiguration::withoutWorkspaceScope()
                ->where('id', $configuration->id)
                ->lockForUpdate()
                ->firstOrFail();

            return $this->configurationService->updateConnectorExecutionConfiguration(
                $account,
                $locked->id,
                ConnectorExecutionConfiguration::fromPayload([
                    ...$locked->connectorExecutionConfiguration()->payload(),
                    ...$adobeConfiguration->toPayload(),
                ]),
            );
        });
    }

    /** @param array<string, string> $locales language by store view code */
    public function persistStoreViewLocales(ConnectorAccount $account, array $locales): SyncConfiguration
    {
        $enabled = $this->contentLocales->enabled((string) $account->workspace_id);

        if (array_diff($locales, $enabled) !== []) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload('store_view_locales must use languages of the company.');
        }

        return DB::transaction(function () use ($account, $locales): SyncConfiguration {
            $configuration = SyncConfiguration::withoutWorkspaceScope()
                ->where('id', $this->reachabilityService->ensureProductsExportConfiguration($account)->id)
                ->lockForUpdate()
                ->firstOrFail();
            $payload = $configuration->connectorExecutionConfiguration()->payload();
            unset($payload['store_view_locales']);

            if ($locales !== []) {
                $payload['store_view_locales'] = $locales;
            }

            // Refuses a wrong store view code before anything is saved.
            AdobeProductExportExecutionConfiguration::storeViewLocalesFrom($payload);

            return $this->configurationService->updateConnectorExecutionConfiguration(
                $account,
                $configuration->id,
                ConnectorExecutionConfiguration::fromPayload($payload),
            );
        });
    }

    public function configureAttributeSet(ConnectorAccount $account, int $attributeSetId): SyncConfiguration
    {
        $this->validateAttributeSetSelection($account, $attributeSetId);

        return $this->persistValidatedAttributeSet($account, $attributeSetId);
    }

    private function hasConfiguredAttributeSet(SyncConfiguration $configuration): bool
    {
        try {
            AdobeProductExportExecutionConfiguration::fromPayload(
                $configuration->connectorExecutionConfiguration()->payload(),
            );

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolvePreferredAttributeSetId(SyncConfiguration $configuration): ?int
    {
        try {
            return AdobeProductExportExecutionConfiguration::fromPayload(
                $configuration->connectorExecutionConfiguration()->payload(),
            )->attributeSetId;
        } catch (\Throwable) {
            return null;
        }
    }

    private function selectedAttributeSetExists(AdobeProductExportExecutionMetadata $metadata): bool
    {
        return $this->attributeSetExistsInCatalogue(
            $metadata->attributeSets,
            $metadata->selectedAttributeSetId,
        );
    }

    private function assertPositiveAttributeSetId(int $attributeSetId): void
    {
        if ($attributeSetId < 1) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload(
                'attribute_set_id must be a positive integer.',
            );
        }
    }

    /**
     * @param  list<array{attribute_set_id: int, attribute_set_name: string}>  $attributeSets
     */
    private function attributeSetExistsInCatalogue(array $attributeSets, int $attributeSetId): bool
    {
        foreach ($attributeSets as $attributeSet) {
            if (($attributeSet['attribute_set_id'] ?? null) === $attributeSetId) {
                return true;
            }
        }

        return false;
    }
}
