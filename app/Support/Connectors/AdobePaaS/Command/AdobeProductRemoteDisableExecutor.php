<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Enums\SyncLiveOutcome;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\ConnectorAccountOperationLock;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Sync\Live\SyncLiveFinding;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class AdobeProductRemoteDisableExecutor
{
    private const int DISABLED_STATUS = 2;

    public function __construct(
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeProductRemoteStateClient $remoteStateClient,
    ) {}

    public function execute(
        string $workspaceId,
        string $connectorAccountId,
        AdobeProductRemoteDeleteSubject $subject,
    ): AdobeProductRemoteDeleteExecutionResult {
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
            return $this->ambiguous('remote_disable_account_lock_timeout', $subject->sku);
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
            return $this->notApplied('remote_disable_already_absent', $subject->sku);
        }

        if (
            $initialGet->classification !== AdobeProductRemoteGetClassification::Found
            || $initialGet->observedState === null
        ) {
            return $this->notApplied('remote_disable_preflight_get_untrusted', $subject->sku);
        }

        if ($initialGet->observedState->entityId !== $logicalEntityId) {
            return $this->notApplied('remote_disable_entity_id_mismatch', $subject->sku);
        }

        if ($initialGet->observedState->status === self::DISABLED_STATUS) {
            return new AdobeProductRemoteDeleteExecutionResult(
                outcome: SyncLiveOutcome::Synchronized,
                reasonCode: 'remote_disable_already_disabled',
                sku: $subject->sku,
                deletedInRemote: false,
                linkPresenceUpdated: false,
                consequentialWriteAttempts: 0,
                reconciliationGetAttempts: 1,
            );
        }

        [$putResult, $putTransport] = $this->remoteStateClient->putProductStatus(
            $context,
            $subject->sku,
            self::DISABLED_STATUS,
        );

        if ($this->isAmbiguousWrite($putResult, $putTransport)) {
            return $this->ambiguous('remote_disable_transport_ambiguous', $subject->sku, 1);
        }

        if (! $this->isSuccessfulWrite($putResult)) {
            return $this->ambiguous('remote_disable_http_rejected', $subject->sku, 1);
        }

        $reconciliation = $this->remoteStateClient->getProductWithContext($context, $subject->sku);

        if (
            $reconciliation->classification === AdobeProductRemoteGetClassification::Found
            && $reconciliation->observedState !== null
            && $reconciliation->observedState->status === self::DISABLED_STATUS
            && $reconciliation->observedState->entityId === $logicalEntityId
        ) {
            return new AdobeProductRemoteDeleteExecutionResult(
                outcome: SyncLiveOutcome::Synchronized,
                reasonCode: 'remote_disable_succeeded',
                sku: $subject->sku,
                deletedInRemote: false,
                linkPresenceUpdated: false,
                consequentialWriteAttempts: 1,
                reconciliationGetAttempts: 1,
            );
        }

        return $this->ambiguous('remote_disable_reconciliation_inconclusive', $subject->sku, 1, 1);
    }

    private function notApplied(string $reasonCode, string $sku): AdobeProductRemoteDeleteExecutionResult
    {
        return new AdobeProductRemoteDeleteExecutionResult(
            outcome: SyncLiveOutcome::NotApplied,
            reasonCode: $reasonCode,
            sku: $sku,
            deletedInRemote: false,
            linkPresenceUpdated: false,
            consequentialWriteAttempts: 0,
            reconciliationGetAttempts: 0,
            findings: [(new SyncLiveFinding($reasonCode, $sku))->toArray()],
        );
    }

    private function ambiguous(
        string $reasonCode,
        string $sku,
        int $writes = 0,
        int $gets = 0,
    ): AdobeProductRemoteDeleteExecutionResult {
        return new AdobeProductRemoteDeleteExecutionResult(
            outcome: SyncLiveOutcome::Ambiguous,
            reasonCode: $reasonCode,
            sku: $sku,
            deletedInRemote: false,
            linkPresenceUpdated: false,
            consequentialWriteAttempts: $writes,
            reconciliationGetAttempts: $gets,
            findings: [(new SyncLiveFinding($reasonCode, $sku))->toArray()],
        );
    }

    private function isSuccessfulWrite(?ConnectorHttpResult $result): bool
    {
        return $result !== null && $result->statusCode >= 200 && $result->statusCode < 300;
    }

    private function isAmbiguousWrite(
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
