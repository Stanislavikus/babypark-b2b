<?php

namespace App\Services\Sync;

use App\Enums\AdobeProductsExportRunStartResult;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdobeProductDeletedInRemoteMerchantService
{
    public function __construct(
        private readonly AdobeProductDeletedInRemoteAuthorizationService $authorization,
        private readonly AdobeProductMagentoRemotePresenceVerificationService $verificationService,
        private readonly AdobeProductsExportRunStarter $exportRunStarter,
        private readonly SyncConfigurationLookupService $configurationLookup,
    ) {}

    public function verify(User $actor, Workspace $workspace, ConnectorAccount $account, Product $product): array
    {
        $this->assertAuthorized($actor, $workspace, $account->id);
        $results = [];
        foreach ($this->productLinks($workspace->id, $account->id, $product) as $link) {
            $results[] = $this->verificationService->verifyLink($workspace->id, $account->id, $link);
        }

        return $results;
    }

    public function recreate(User $actor, Workspace $workspace, ConnectorAccount $account, Product $product): AdobeProductsExportRunStartResult
    {
        $this->assertAuthorized($actor, $workspace, $account->id);

        return $this->exportRunStarter->startLive($actor, $workspace, $account->id, [(string) $product->id], true);
    }

    public function unlink(User $actor, Workspace $workspace, ConnectorAccount $account, Product $product): int
    {
        $this->assertAuthorized($actor, $workspace, $account->id);
        $links = $this->productLinks($workspace->id, $account->id, $product);
        if ($links === []) {
            return 0;
        }
        $removed = 0;
        DB::transaction(function () use ($actor, $workspace, $account, $product, $links, &$removed): void {
            foreach ($links as $link) {
                $link->delete();
                $removed++;
            }
            $this->recordSyncRunItem($actor, $workspace, $account, $product, $removed);
        });

        return $removed;
    }

    private function assertAuthorized(User $actor, Workspace $workspace, string $connectorAccountId): void
    {
        if (! $this->authorization->canExecute($actor, $workspace, $connectorAccountId)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    private function productLinks(string $workspaceId, string $connectorAccountId, Product $product): array
    {
        $variantIds = ProductVariant::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('product_id', $product->id)->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return ExternalRecordLink::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('connector_account_id', $connectorAccountId)->where(function ($query) use ($product, $variantIds): void {
            $query->where('product_id', $product->id);
            if ($variantIds !== []) {
                $query->orWhereIn('product_variant_id', $variantIds);
            }
        })->get()->filter(static fn (ExternalRecordLink $link): bool => $link->hasTrustedIdentity())->values()->all();
    }

    private function recordSyncRunItem(User $actor, Workspace $workspace, ConnectorAccount $account, Product $product, int $removedLinkCount): void
    {
        $configuration = $this->configurationLookup->findProductsDefaultContext($account);
        if ($configuration === null || $configuration->operational_state !== SyncConfigurationOperationalState::Enabled || $configuration->data_domain !== SyncDataDomain::Products) {
            return;
        }
        DB::transaction(function () use ($actor, $workspace, $configuration, $product, $removedLinkCount): void {
            $run = SyncRun::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspace->id,
                'sync_configuration_id' => $configuration->id,
                'configuration_revision' => $configuration->configuration_revision,
                'mode' => SyncRunMode::Live,
                'semantic_operation' => SyncSemanticOperation::Export,
                'status' => SyncRunStatus::Completed,
                'initiated_by_user_id' => $actor->id,
                'configuration_snapshot' => ['merchant_manual_operation' => 'unlink_deleted_in_remote_magento_link', 'removed_link_count' => $removedLinkCount],
                'started_at' => now(),
                'completed_at' => now(),
            ]);
            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspace->id,
                'sync_run_id' => $run->id,
                'product_id' => $product->id,
                'outcome' => 'synchronized',
                'findings' => [['code' => 'unlink_deleted_in_remote_magento_link', 'subject' => (string) $product->id, 'context' => ['removed_link_count' => $removedLinkCount]]],
            ]);
        });
    }
}
