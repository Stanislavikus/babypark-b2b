<?php

namespace App\Services\Sync;

use App\Enums\AdobeProductsExportRunStartResult;
use App\Enums\SyncSemanticOperation;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Sync\Exceptions\SyncLiveAdmissionException;
use App\Support\Sync\Exceptions\SyncPreviewAdmissionException;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AdobeProductsExportRunStarter
{
    public function __construct(
        private readonly AdobeProductsExportPreviewAuthorizationService $previewAuthorizationService,
        private readonly AdobeProductsExportLiveAuthorizationService $liveAuthorizationService,
        private readonly SyncPreviewMerchantReadService $previewMerchantReadService,
        private readonly SyncLiveMerchantReadService $liveMerchantReadService,
        private readonly SyncConfigurationLookupService $configurationLookupService,
        private readonly SyncActiveRunReadQuery $activeRunReadQuery,
    ) {}

    /** @param  bool  $onlyChanged  keep the answers of the last check for products that did not change since */
    public function startPreview(
        User $user,
        Workspace $workspace,
        string $connectorAccountId,
        bool $onlyChanged = false,
    ): AdobeProductsExportRunStartResult {
        if (! $this->previewAuthorizationService->canAccess($user, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $readModel = $this->previewMerchantReadService->project($user, $workspace, $connectorAccountId);

        if ($readModel->hasActiveRun
            || ! $readModel->canStartPreview
            || $this->activeRunReadQuery->isBlocked($workspace->id, $readModel->configurationId)) {
            return AdobeProductsExportRunStartResult::Blocked;
        }

        try {
            $account = $this->previewAuthorizationService
                ->resolveConnectorAccount($user, $workspace, $connectorAccountId);
            $configuration = $this->configurationLookupService->findProductsDefaultContext($account);

            if ($configuration === null) {
                return AdobeProductsExportRunStartResult::Blocked;
            }

            // Resolved at call time: final service, tests substitute it through the container (Stage2A2MerchantPreviewConformanceTest).
            app(SyncPreviewAdmissionService::class)->admit(
                $user,
                $account,
                $configuration->id,
                SyncSemanticOperation::Export,
                $onlyChanged,
            );
        } catch (AuthorizationException $authorizationException) {
            throw $authorizationException;
        } catch (SyncPreviewAdmissionException) {
            return AdobeProductsExportRunStartResult::Blocked;
        } catch (Throwable $exception) {
            Log::warning('sync_preview.start_failed', [
                'workspace_id' => $workspace->id,
                'connector_account_id' => $connectorAccountId,
                'exception' => $exception,
            ]);

            Notification::make()
                ->title(__('sync_preview.errors.start_failed'))
                ->danger()
                ->send();

            return AdobeProductsExportRunStartResult::Failed;
        }

        return AdobeProductsExportRunStartResult::Started;
    }

    /**
     * @param  list<int|string>|null  $productIds
     */
    public function startLive(
        User $user,
        Workspace $workspace,
        string $connectorAccountId,
        ?array $productIds = null,
    ): AdobeProductsExportRunStartResult {
        if (! $this->liveAuthorizationService->canAccessLive($user, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $readModel = $this->liveMerchantReadService->project($user, $workspace, $connectorAccountId);

        if (! $readModel->canStartLive) {
            return AdobeProductsExportRunStartResult::Blocked;
        }

        try {
            $account = $this->liveAuthorizationService
                ->resolveConnectorAccount($user, $workspace, $connectorAccountId);
            $configuration = $this->configurationLookupService->findProductsDefaultContext($account);

            if ($configuration === null) {
                return AdobeProductsExportRunStartResult::Blocked;
            }

            // Resolved at call time: final service, tests substitute it through the container (Stage2A2MerchantPreviewConformanceTest).
            app(SyncLiveAdmissionService::class)->admit(
                $user,
                $account,
                $configuration->id,
                $productIds,
            );
        } catch (AuthorizationException $authorizationException) {
            throw $authorizationException;
        } catch (SyncLiveAdmissionException $exception) {
            if ($exception->isRuntimeNotReady()) {
                Notification::make()
                    ->title(__('sync_live.errors.runtime_not_ready'))
                    ->danger()
                    ->send();
            }

            return AdobeProductsExportRunStartResult::Blocked;
        } catch (Throwable $exception) {
            Log::warning('sync_live.start_failed', [
                'workspace_id' => $workspace->id,
                'connector_account_id' => $connectorAccountId,
                'exception' => $exception,
            ]);

            Notification::make()
                ->title(__('sync_live.errors.start_failed'))
                ->danger()
                ->send();

            return AdobeProductsExportRunStartResult::Failed;
        }

        return AdobeProductsExportRunStartResult::Started;
    }
}
