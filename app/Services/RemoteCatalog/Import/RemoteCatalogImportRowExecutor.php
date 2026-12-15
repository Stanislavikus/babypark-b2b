<?php

namespace App\Services\RemoteCatalog\Import;

use App\Enums\ProductLifecycleStatus;
use App\Models\ConnectorAccount;
use App\Models\ProductVariant;
use App\Models\RemoteCatalogSnapshot;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\MasterProductDraftCreator;
use App\Services\ProductImport\ProductImportApplyContext;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshot;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeProductEntityTrustVerifier;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeProductMerchantConfirmedLinkPersister;
use App\Support\RemoteCatalog\Import\AdobeRemoteCatalogImportLineFactory;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportRowResult;
use App\Support\Sync\EntityTrust\Exceptions\EntityTrustException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class RemoteCatalogImportRowExecutor
{
    public function __construct(
        private readonly RemoteCatalogImportAuthorization $authorization,
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeProductEntityTrustVerifier $verifier,
        private readonly AdobeConnectorAccountTargetSnapshotResolver $targetSnapshotResolver,
        private readonly AdobeRemoteCatalogImportLineFactory $lineFactory,
        private readonly MasterProductDraftCreator $draftCreator,
        private readonly AdobeProductMerchantConfirmedLinkPersister $linkPersister,
    ) {}

    public function execute(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        RemoteCatalogSnapshotItem $item,
    ): RemoteCatalogImportRowResult {
        $this->authorization->assertCanImport($actor, $workspace);

        $membership = $this->workspaceAuthorization->activeMembership($actor, $workspace);
        if ($membership === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $line = $this->lineFactory->fromSnapshotItem($item);
        $name = $line->name !== '' ? $line->name : $line->sku;
        $context = $this->contextFactory->create($workspace->id, $account->id);

        try {
            $verified = $this->verifier->verifySimpleOrChild($context, $line->sku);
        } catch (EntityTrustException $exception) {
            return new RemoteCatalogImportRowResult(
                snapshotItemId: (string) $item->id,
                sku: $line->sku,
                name: $name,
                outcome: RemoteCatalogImportRowResult::OUTCOME_SKIPPED_REMOTE_CHANGED,
                messageKey: 'product_channels.remote_catalog.import.result.remote_changed',
            );
        }

        if (! $this->snapshotStillMatchesFreshRead($account, $item, $verified->sku, $verified->logicalEntityId, $verified->typeId)) {
            return new RemoteCatalogImportRowResult(
                snapshotItemId: (string) $item->id,
                sku: $line->sku,
                name: $name,
                outcome: RemoteCatalogImportRowResult::OUTCOME_SKIPPED_REMOTE_CHANGED,
                messageKey: 'product_channels.remote_catalog.import.result.remote_changed',
            );
        }

        $importName = trim($verified->name) !== '' ? trim($verified->name) : $name;
        $brandContext = new ProductImportApplyContext($workspace, []);
        [$brandId] = $brandContext->resolveBrandId($line->providerBrandLabel);

        try {
            $productId = DB::transaction(function () use ($workspace, $line, $importName, $brandId, $verified, $account, $membership): string {
                $index = RemoteCatalogImportSkuIndex::build($workspace, [$line->sku]);
                $activeMatches = array_filter(
                    $index->exactMatches($line->sku),
                    static fn ($match): bool => $match->isActivePlatformMatch(),
                );

                if ($activeMatches !== []) {
                    throw new RemoteCatalogImportRowSkippedException('exists');
                }

                $payload = [
                    'name' => $importName,
                    'sku' => $verified->sku,
                    'lifecycle_status' => ProductLifecycleStatus::Draft->value,
                ];

                if ($brandId !== null) {
                    $payload['brand_id'] = $brandId;
                }

                $product = $this->draftCreator->create($workspace, $payload);
                $variant = ProductVariant::withoutWorkspaceScope()
                    ->where('workspace_id', $workspace->id)
                    ->where('product_id', $product->id)
                    ->orderBy('id')
                    ->first();

                if (! $variant instanceof ProductVariant) {
                    throw new RemoteCatalogImportRowFailedException('variant_missing');
                }

                $this->linkPersister->establishVariantLink(
                    $workspace->id,
                    $account->id,
                    $variant,
                    $verified->sku,
                    $verified->discriminator(),
                    $membership,
                    allowLegacyUpgrade: false,
                    allowRelink: false,
                );

                return (string) $product->id;
            });

            return new RemoteCatalogImportRowResult(
                snapshotItemId: (string) $item->id,
                sku: $line->sku,
                name: $importName,
                outcome: RemoteCatalogImportRowResult::OUTCOME_CREATED_LINKED,
                productId: $productId,
                messageKey: 'product_channels.remote_catalog.import.result.created_linked',
            );
        } catch (RemoteCatalogImportRowSkippedException) {
            return new RemoteCatalogImportRowResult(
                snapshotItemId: (string) $item->id,
                sku: $line->sku,
                name: $importName,
                outcome: RemoteCatalogImportRowResult::OUTCOME_SKIPPED_EXISTS,
                messageKey: 'product_channels.remote_catalog.import.result.already_in_platform',
            );
        } catch (EntityTrustException|Throwable) {
            return new RemoteCatalogImportRowResult(
                snapshotItemId: (string) $item->id,
                sku: $line->sku,
                name: $importName,
                outcome: RemoteCatalogImportRowResult::OUTCOME_FAILED,
                messageKey: 'product_channels.remote_catalog.import.result.failed',
            );
        }
    }

    private function snapshotStillMatchesFreshRead(
        ConnectorAccount $account,
        RemoteCatalogSnapshotItem $item,
        string $verifiedSku,
        int $verifiedLogicalEntityId,
        string $verifiedType,
    ): bool {
        $line = $this->lineFactory->fromSnapshotItem($item);

        if (strtolower($verifiedType) !== 'simple' || $line->remoteType !== 'simple') {
            return false;
        }

        if ($line->sku !== trim($verifiedSku)) {
            return false;
        }

        $snapshotLogical = trim($line->externalKey);
        if ($snapshotLogical === '' || ! ctype_digit($snapshotLogical) || (int) $snapshotLogical !== $verifiedLogicalEntityId) {
            return false;
        }

        $item->loadMissing('snapshot');
        $snapshot = $item->snapshot;
        $itemTarget = $snapshot instanceof RemoteCatalogSnapshot
            ? AdobeConnectorAccountTargetSnapshot::fromEnvelopeArray($snapshot->target_context ?? [])
            : null;
        $currentTarget = $this->targetSnapshotResolver->resolve($account);

        if (! $itemTarget instanceof AdobeConnectorAccountTargetSnapshot) {
            return false;
        }

        return $itemTarget->equals($currentTarget);
    }
}

final class RemoteCatalogImportRowSkippedException extends \RuntimeException {}

final class RemoteCatalogImportRowFailedException extends \RuntimeException {}
