<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use Illuminate\Support\Str;

final class OdooNameWriteBackService
{
    public function __construct(
        private readonly OdooConnectorAccess $access,
        private readonly OdooWriteBackGate $gate,
        private readonly OdooWriteBackContextResolver $contextResolver,
        private readonly OdooWriteClient $writeClient,
        private readonly OdooWriteResponseNormalizer $normalizer,
        private readonly OdooWriteOperationRepository $operations,
        private readonly OdooWritePayloadHasher $hasher,
        private readonly OdooWriteBackFailureFinalizer $failureFinalizer,
        private readonly OdooTemplateNameRefresher $refresher,
    ) {}

    public function push(User $actor, Workspace $workspace, Product $product, bool $dryRun = false): OdooWriteBackPushResult
    {
        $this->access->assertCanManage($actor, $workspace);

        return $this->send($workspace, $product, $dryRun, isAutomatic: false);
    }

    /** Only for {@see OdooNameAutoReturn}, which a person switched on and which checks that the name is approved. */
    public function pushAutomated(Workspace $workspace, Product $product): OdooWriteBackPushResult
    {
        return $this->send($workspace, $product, false, isAutomatic: true);
    }

    private function send(Workspace $workspace, Product $product, bool $dryRun, bool $isAutomatic): OdooWriteBackPushResult
    {
        if ((string) $product->workspace_id !== (string) $workspace->id) {
            return OdooWriteBackPushResult::skipped('workspace_mismatch');
        }

        $dataSource = $this->contextResolver->odooSource($workspace);
        if ($dataSource === null) {
            return OdooWriteBackPushResult::skipped('no_odoo_source');
        }

        $writeSettings = OdooWriteSourceSettings::from($dataSource);
        $sourceRecord = $this->contextResolver->templateRecord($dataSource, $product);

        if ($skip = $this->gate->skipReasonForCommon($dataSource, $writeSettings, $sourceRecord, $product, isAutomaticName: $isAutomatic)) {
            return OdooWriteBackPushResult::skipped($skip);
        }

        assert($sourceRecord instanceof SourceRecord);

        if (! $this->gate->prepStateAllowsName($sourceRecord)) {
            return OdooWriteBackPushResult::skipped('prep_state');
        }

        $intended = trim((string) $product->name);
        if ($intended === '') {
            return OdooWriteBackPushResult::skipped('empty_name');
        }

        $snapshot = is_array($sourceRecord->source_snapshot) ? $sourceRecord->source_snapshot : [];
        $expectedName = isset($snapshot['name']) && is_string($snapshot['name']) ? $snapshot['name'] : '';

        if ($expectedName !== '' && $intended === $expectedName) {
            return OdooWriteBackPushResult::skipped('unchanged_local');
        }

        $payload = ['name' => $intended, 'lang' => (string) config('odoo.write.lang')];
        $payloadHash = $this->hasher->hash($payload);

        if ($dryRun) {
            return new OdooWriteBackPushResult('dry_run', message: $intended);
        }

        $writer = $this->contextResolver->writerAccount($dataSource);
        if ($writer === null) {
            return OdooWriteBackPushResult::skipped('no_writer');
        }

        $writeSettings->assertWriterAccount($dataSource, $writer);

        $requestId = (string) Str::uuid();
        $journal = $this->operations->createPending([
            'workspace_id' => $workspace->id,
            'data_source_id' => $dataSource->id,
            'source_record_id' => $sourceRecord->id,
            'product_id' => $product->id,
            'external_id' => $sourceRecord->external_id,
            'operation' => SourceWriteOperationType::SetName,
            'payload_hash' => $payloadHash,
            'intended_value' => $intended,
            'expected_name' => $expectedName,
        ], $requestId);

        $reader = $this->contextResolver->readerAccount($dataSource);

        try {
            $call = $this->writeClient->call($writer, OdooWriteClient::METHOD_SET_NAME, [
                'ids' => [(int) $sourceRecord->external_id],
                'name' => $intended,
                'lang' => (string) config('odoo.write.lang'),
                'request_id' => $requestId,
                'expected_name' => $expectedName,
            ], $writeSettings->odooDatabase);
        } catch (\Throwable $throwable) {
            $attempts = $throwable instanceof OdooWriteCallException ? $throwable->attempts : 1;
            $this->failureFinalizer->finalizeFromThrowable($journal, $dataSource, $throwable, $attempts);

            return OdooWriteBackPushResult::completed($journal->fresh());
        }

        $normalized = $this->normalizer->normalize(OdooWriteClient::METHOD_SET_NAME, $call->decoded);
        $status = $this->mapStatus($normalized->outcome);

        if ($status === SourceWriteOperationStatus::RejectedStale) {
            $this->refresher->refresh($dataSource, $reader, $sourceRecord->fresh());
            $refreshedSnapshot = is_array($sourceRecord->fresh()->source_snapshot) ? $sourceRecord->fresh()->source_snapshot : [];
            $currentOdooName = isset($refreshedSnapshot['name']) ? (string) $refreshedSnapshot['name'] : '';

            if ($currentOdooName === $intended) {
                $status = SourceWriteOperationStatus::Unchanged;
            } else {
                $this->failureFinalizer->save(
                    $journal,
                    SourceWriteOperationStatus::RejectedStale,
                    reason: $normalized->reason,
                    attempts: $call->attempts,
                    httpStatus: $call->httpStatus,
                    appliedValue: $normalized->currentName ?? $currentOdooName,
                );

                return OdooWriteBackPushResult::completed($journal->fresh());
            }
        }

        $this->failureFinalizer->save(
            $journal,
            $status,
            reason: $normalized->reason,
            attempts: $call->attempts,
            httpStatus: $call->httpStatus,
            appliedValue: $normalized->appliedValue ?? ($status === SourceWriteOperationStatus::Applied ? $intended : null),
        );

        if ($status === SourceWriteOperationStatus::Applied || $status === SourceWriteOperationStatus::Unchanged) {
            $this->refresher->refresh($dataSource, $reader, $sourceRecord->fresh());
        }

        return OdooWriteBackPushResult::completed($journal->fresh());
    }

    private function mapStatus(OdooWriteNormalizedOutcome $outcome): SourceWriteOperationStatus
    {
        return match ($outcome) {
            OdooWriteNormalizedOutcome::Applied => SourceWriteOperationStatus::Applied,
            OdooWriteNormalizedOutcome::Unchanged => SourceWriteOperationStatus::Unchanged,
            OdooWriteNormalizedOutcome::Proposed => SourceWriteOperationStatus::Proposed,
            OdooWriteNormalizedOutcome::RejectedStale => SourceWriteOperationStatus::RejectedStale,
            OdooWriteNormalizedOutcome::RejectedInvalid => SourceWriteOperationStatus::RejectedInvalid,
            OdooWriteNormalizedOutcome::FailedProtocol => SourceWriteOperationStatus::Failed,
        };
    }
}
