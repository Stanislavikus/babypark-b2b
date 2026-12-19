<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Enums\SyncLiveOutcome;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\AdobePaaSStoreCode;
use App\Support\Connectors\ConnectorAccountOperationLock;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Sync\Live\SyncLiveFinding;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class AdobeProductRemoteDeleteExecutor
{
    public function __construct(
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeProductRemoteStateClient $remoteStateClient,
        private readonly AdobeProductRemoteDeleteLinkPresencePersister $presencePersister,
    ) {}

    public function execute(
        string $workspaceId,
        string $connectorAccountId,
        AdobeProductRemoteDeleteSubject $subject,
        ?string $confirmedSku = null,
    ): AdobeProductRemoteDeleteExecutionResult {
        if ($confirmedSku !== null && ! hash_equals($subject->sku, $confirmedSku)) {
            return $this->notApplied('confirmed_sku_mismatch', $subject->sku);
        }

        try {
            AdobePaaSStoreCode::parse($this->contextFactory->create($workspaceId, $connectorAccountId)->storeCode);
        } catch (\Throwable) {
            return $this->notApplied('store_code_all_forbidden', $subject->sku);
        }

        try {
            return Cache::lock(
                ConnectorAccountOperationLock::cacheKey($connectorAccountId),
                $this->operationLockSeconds(),
            )->block(5, fn (): AdobeProductRemoteDeleteExecutionResult => $this->executeLocked(
                $workspaceId,
                $connectorAccountId,
                $subject,
            ));
        } catch (LockTimeoutException) {
            return $this->ambiguous('remote_delete_account_lock_timeout', $subject->sku);
        }
    }

    private function executeLocked(
        string $workspaceId,
        string $connectorAccountId,
        AdobeProductRemoteDeleteSubject $subject,
    ): AdobeProductRemoteDeleteExecutionResult {
        $logicalEntityId = $this->parseLogicalEntityId((string) $subject->link->external_record_discriminator);

        if ($logicalEntityId === null) {
            return $this->notApplied('trusted_link_discriminator_invalid', $subject->sku);
        }

        $context = $this->contextFactory->create($workspaceId, $connectorAccountId);
        $initialGet = $this->remoteStateClient->getProductWithContext($context, $subject->sku);

        if ($initialGet->classification === AdobeProductRemoteGetClassification::TrustedKnownMissing) {
            $updated = $this->presencePersister->markDeletedInRemote($subject->link);

            return new AdobeProductRemoteDeleteExecutionResult(
                outcome: SyncLiveOutcome::NotApplied,
                reasonCode: 'remote_delete_already_absent',
                sku: $subject->sku,
                deletedInRemote: true,
                linkPresenceUpdated: $updated,
                consequentialWriteAttempts: 0,
                reconciliationGetAttempts: 1,
                findings: [$this->finding('remote_delete_already_absent', $subject->sku)->toArray()],
            );
        }

        if (
            $initialGet->classification !== AdobeProductRemoteGetClassification::Found
            || $initialGet->observedState === null
        ) {
            return $this->notApplied('remote_delete_preflight_get_untrusted', $subject->sku);
        }

        if ($initialGet->observedState->entityId !== $logicalEntityId) {
            return $this->notApplied('remote_delete_entity_id_mismatch', $subject->sku, context: [
                'trusted_entity_id' => $logicalEntityId,
                'remote_entity_id' => $initialGet->observedState->entityId,
            ]);
        }

        [$deleteResult, $deleteTransport] = $this->remoteStateClient->deleteProduct($context, $subject->sku);

        if ($this->isAmbiguousDelete($deleteResult, $deleteTransport)) {
            return $this->ambiguous(
                'remote_delete_transport_or_server_ambiguous',
                $subject->sku,
                consequentialWriteAttempts: 1,
            );
        }

        if (! $this->isSuccessfulDelete($deleteResult)) {
            return $this->ambiguous(
                'remote_delete_http_rejected',
                $subject->sku,
                consequentialWriteAttempts: 1,
                context: ['status' => $deleteResult?->statusCode],
            );
        }

        $reconciliation = $this->remoteStateClient->getProductWithContext($context, $subject->sku);

        if ($reconciliation->classification === AdobeProductRemoteGetClassification::TrustedKnownMissing) {
            $updated = $this->presencePersister->markDeletedInRemote($subject->link);

            return new AdobeProductRemoteDeleteExecutionResult(
                outcome: SyncLiveOutcome::Synchronized,
                reasonCode: 'remote_delete_succeeded',
                sku: $subject->sku,
                deletedInRemote: true,
                linkPresenceUpdated: $updated,
                consequentialWriteAttempts: 1,
                reconciliationGetAttempts: 1,
            );
        }

        return $this->ambiguous(
            'remote_delete_reconciliation_inconclusive',
            $subject->sku,
            consequentialWriteAttempts: 1,
            reconciliationGetAttempts: 1,
        );
    }

    private function notApplied(
        string $reasonCode,
        string $sku,
        array $context = [],
    ): AdobeProductRemoteDeleteExecutionResult {
        return new AdobeProductRemoteDeleteExecutionResult(
            outcome: SyncLiveOutcome::NotApplied,
            reasonCode: $reasonCode,
            sku: $sku,
            deletedInRemote: false,
            linkPresenceUpdated: false,
            consequentialWriteAttempts: 0,
            reconciliationGetAttempts: 0,
            findings: [$this->finding($reasonCode, $sku, $context)->toArray()],
        );
    }

    private function ambiguous(
        string $reasonCode,
        string $sku,
        int $consequentialWriteAttempts = 0,
        int $reconciliationGetAttempts = 0,
        array $context = [],
    ): AdobeProductRemoteDeleteExecutionResult {
        return new AdobeProductRemoteDeleteExecutionResult(
            outcome: SyncLiveOutcome::Ambiguous,
            reasonCode: $reasonCode,
            sku: $sku,
            deletedInRemote: false,
            linkPresenceUpdated: false,
            consequentialWriteAttempts: $consequentialWriteAttempts,
            reconciliationGetAttempts: $reconciliationGetAttempts,
            findings: [$this->finding($reasonCode, $sku, $context)->toArray()],
        );
    }

    /**
     * @param  array<string, scalar|null>  $context
     */
    private function finding(string $code, string $sku, array $context = []): SyncLiveFinding
    {
        return new SyncLiveFinding($code, $sku, $context);
    }

    private function isSuccessfulDelete(?ConnectorHttpResult $result): bool
    {
        return $result !== null && $result->statusCode >= 200 && $result->statusCode < 300;
    }

    private function isAmbiguousDelete(
        ?ConnectorHttpResult $result,
        ?ConnectorTransportException $transportException,
    ): bool {
        if ($transportException !== null || $result === null) {
            return true;
        }

        return $result->statusCode >= 500;
    }

    private function parseLogicalEntityId(string $discriminator): ?int
    {
        if (preg_match('/^[1-9][0-9]*$/', $discriminator) !== 1) {
            return null;
        }

        $entityId = (int) $discriminator;

        return (string) $entityId === $discriminator ? $entityId : null;
    }

    private function operationLockSeconds(): int
    {
        return max(
            180,
            (int) config('sync_runtime.live_job_timeout_seconds')
                + (int) config('sync_runtime.max_inflight_external_request_seconds'),
        );
    }
}
