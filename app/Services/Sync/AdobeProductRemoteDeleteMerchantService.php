<?php

namespace App\Services\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteExecutionResult;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteExecutor;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteSubjectResolver;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDisableExecutor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdobeProductRemoteDeleteMerchantService
{
    public function __construct(
        private readonly AdobeProductRemoteDeleteAuthorizationService $authorization,
        private readonly AdobeProductRemoteDeletePreviewService $previewService,
        private readonly AdobeProductRemoteDeleteSubjectResolver $subjectResolver,
        private readonly AdobeProductRemoteDeleteExecutor $deleteExecutor,
        private readonly AdobeProductRemoteDisableExecutor $disableExecutor,
        private readonly SyncConfigurationLookupService $configurationLookup,
    ) {}

    public function preview(
        User $actor,
        Workspace $workspace,
        string $connectorAccountId,
        Product $product,
    ): AdobeProductRemoteDeletePreview {
        $this->assertAuthorized($actor, $workspace, $connectorAccountId);

        return $this->previewService->preview($workspace->id, $connectorAccountId, $product);
    }

    public function delete(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        Product $product,
        string $confirmedSku,
    ): AdobeProductRemoteDeleteExecutionResult {
        $this->assertAuthorized($actor, $workspace, $account->id);

        $resolution = $this->subjectResolver->resolve($workspace->id, $account->id, $product);

        if (! $resolution->isResolved() || $resolution->subject === null) {
            throw new AuthorizationException('Remote delete subject is not resolvable.');
        }

        $result = $this->deleteExecutor->execute(
            $workspace->id,
            $account->id,
            $resolution->subject,
            $confirmedSku,
        );

        $this->recordSyncRunItem($actor, $workspace, $account, $product, $result, 'remote_delete');

        return $result;
    }

    public function disable(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        Product $product,
    ): AdobeProductRemoteDeleteExecutionResult {
        $this->assertAuthorized($actor, $workspace, $account->id);

        $resolution = $this->subjectResolver->resolve($workspace->id, $account->id, $product);

        if (! $resolution->isResolved() || $resolution->subject === null) {
            throw new AuthorizationException('Remote disable subject is not resolvable.');
        }

        $result = $this->disableExecutor->execute($workspace->id, $account->id, $resolution->subject);
        $this->recordSyncRunItem($actor, $workspace, $account, $product, $result, 'remote_disable');

        return $result;
    }

    private function assertAuthorized(User $actor, Workspace $workspace, string $connectorAccountId): void
    {
        if (! $this->authorization->canExecute($actor, $workspace, $connectorAccountId)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    private function recordSyncRunItem(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        Product $product,
        AdobeProductRemoteDeleteExecutionResult $result,
        string $operation,
    ): void {
        $configuration = $this->configurationLookup->findProductsDefaultContext($account);

        if ($configuration === null
            || $configuration->operational_state !== SyncConfigurationOperationalState::Enabled
            || $configuration->data_domain !== SyncDataDomain::Products) {
            return;
        }

        DB::transaction(function () use ($actor, $workspace, $configuration, $product, $result, $operation): void {
            $run = SyncRun::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspace->id,
                'sync_configuration_id' => $configuration->id,
                'configuration_revision' => $configuration->configuration_revision,
                'mode' => SyncRunMode::Live,
                'semantic_operation' => SyncSemanticOperation::Export,
                'status' => SyncRunStatus::Completed,
                'initiated_by_user_id' => $actor->id,
                'configuration_snapshot' => [
                    'merchant_manual_operation' => $operation,
                    'sku' => $result->sku,
                    'reason_code' => $result->reasonCode,
                ],
                'started_at' => now(),
                'completed_at' => now(),
            ]);

            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspace->id,
                'sync_run_id' => $run->id,
                'product_id' => $product->id,
                'outcome' => $result->outcome->value,
                'findings' => array_merge($result->findings, [
                    [
                        'code' => $operation,
                        'subject' => $result->sku,
                        'context' => [
                            'reason_code' => $result->reasonCode,
                            'deleted_in_remote' => $result->deletedInRemote,
                            'link_presence_updated' => $result->linkPresenceUpdated,
                        ],
                    ],
                ]),
            ]);
        });
    }
}
