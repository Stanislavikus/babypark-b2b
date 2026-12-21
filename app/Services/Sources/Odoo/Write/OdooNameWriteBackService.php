<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\SourceWriteOperation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooForbiddenException;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use Illuminate\Support\Carbon;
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
        private readonly OdooWriteAuthDisabler $authDisabler,
        private readonly OdooTemplateNameRefresher $refresher,
    ) {}

    public function push(User $actor, Workspace $workspace, Product $product, bool $dryRun = false): OdooWriteBackPushResult
    {
        $this->access->assertCanManage($actor, $workspace);

        if ((string) $product->workspace_id !== (string) $workspace->id) {
            return OdooWriteBackPushResult::skipped('workspace_mismatch');
        }

        $dataSource = $this->contextResolver->odooSource($workspace);
        if ($dataSource === null) {
            return OdooWriteBackPushResult::skipped('no_odoo_source');
        }

        $writeSettings = OdooWriteSourceSettings::from($dataSource);
        $sourceRecord = $this->contextResolver->templateRecord($dataSource, $product);

        if ($skip = $this->gate->skipReasonForCommon($dataSource, $writeSettings, $sourceRecord, $product)) {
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

        $lastHash = $this->operations->lastSuccessfulHash(
            (string) $workspace->id,
            (string) $sourceRecord->id,
            SourceWriteOperationType::SetName,
        );

        if ($lastHash === $payloadHash) {
            return OdooWriteBackPushResult::skipped('unchanged_payload');
        }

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
            $decoded = $this->writeClient->call($writer, OdooWriteClient::METHOD_SET_NAME, [
                'ids' => [(int) $sourceRecord->external_id],
                'name' => $intended,
                'lang' => (string) config('odoo.write.lang'),
                'request_id' => $requestId,
                'expected_name' => $expectedName,
            ], $writeSettings->odooDatabase);
        } catch (OdooAuthException|OdooForbiddenException $exception) {
            $this->authDisabler->disableWrite($dataSource, $exception instanceof OdooAuthException ? 'auth' : 'forbidden');
            $this->finalize($journal, SourceWriteOperationStatus::Failed, reason: 'auth', httpStatus: $exception instanceof OdooAuthException ? 401 : 403);

            return OdooWriteBackPushResult::completed($journal->fresh());
        } catch (\Throwable) {
            $this->finalize($journal, SourceWriteOperationStatus::Failed, reason: 'transport');

            return OdooWriteBackPushResult::completed($journal->fresh());
        }

        $normalized = $this->normalizer->normalize(OdooWriteClient::METHOD_SET_NAME, $decoded);
        $status = $this->mapStatus($normalized->outcome);

        if ($status === SourceWriteOperationStatus::RejectedStale) {
            $this->refresher->refresh($dataSource, $reader, $sourceRecord->fresh());
            $refreshedSnapshot = is_array($sourceRecord->fresh()->source_snapshot) ? $sourceRecord->fresh()->source_snapshot : [];
            $currentOdooName = isset($refreshedSnapshot['name']) ? (string) $refreshedSnapshot['name'] : '';

            if ($currentOdooName === $intended) {
                $status = SourceWriteOperationStatus::Unchanged;
            } else {
                $this->finalize(
                    $journal,
                    SourceWriteOperationStatus::RejectedStale,
                    reason: $normalized->reason,
                    appliedValue: $normalized->currentName ?? $currentOdooName,
                );

                return OdooWriteBackPushResult::completed($journal->fresh());
            }
        }

        $this->finalize(
            $journal,
            $status,
            reason: $normalized->reason,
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

    private function finalize(
        SourceWriteOperation $journal,
        SourceWriteOperationStatus $status,
        ?string $reason = null,
        ?string $appliedValue = null,
        ?int $httpStatus = null,
    ): void {
        $journal->fill([
            'status' => $status,
            'reason' => $reason,
            'applied_value' => $appliedValue,
            'http_status' => $httpStatus,
            'attempts' => $journal->attempts + 1,
            'completed_at' => Carbon::now(),
        ]);
        $journal->save();
    }
}
