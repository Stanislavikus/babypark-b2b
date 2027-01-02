<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Models\OdooStatusHold;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use Illuminate\Support\Str;

final class OdooStatusWriteBackService
{
    public function __construct(
        private readonly OdooConnectorAccess $access,
        private readonly OdooWriteBackGate $gate,
        private readonly OdooWriteBackContextResolver $contextResolver,
        private readonly OdooWriteBackAdobeResolver $adobeResolver,
        private readonly OdooMagentoCategoryLinesFormatter $categoryFormatter,
        private readonly OdooWriteClient $writeClient,
        private readonly OdooWriteResponseNormalizer $normalizer,
        private readonly OdooWriteOperationRepository $operations,
        private readonly OdooWritePayloadHasher $hasher,
        private readonly OdooWriteBackFailureFinalizer $failureFinalizer,
        private readonly OdooWriteBackSaasUrlResolver $saasUrlResolver,
    ) {}

    public function pushAutomated(Product $product, bool $dryRun = false): OdooWriteBackPushResult
    {
        $workspace = Workspace::query()->find($product->workspace_id);
        if ($workspace === null) {
            return OdooWriteBackPushResult::skipped('workspace_mismatch');
        }

        return $this->pushInternal(null, $workspace, $product, $dryRun);
    }

    public function push(User $actor, Workspace $workspace, Product $product, bool $dryRun = false): OdooWriteBackPushResult
    {
        $this->access->assertCanManage($actor, $workspace);

        return $this->pushInternal($actor, $workspace, $product, $dryRun);
    }

    private function pushInternal(?User $actor, Workspace $workspace, Product $product, bool $dryRun): OdooWriteBackPushResult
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

        if ($skip = $this->gate->skipReasonForCommon($dataSource, $writeSettings, $sourceRecord, $product)) {
            return OdooWriteBackPushResult::skipped($skip);
        }

        assert($sourceRecord instanceof SourceRecord);

        try {
            $adobeAccount = $this->adobeResolver->statusStore($dataSource);
            if ($adobeAccount === null) {
                return OdooWriteBackPushResult::skipped('no_adobe_account');
            }
            $magentoCategories = $this->categoryFormatter->formatForProduct($adobeAccount, $product);
        } catch (OdooStatusHeld $held) {
            if (! $dryRun) {
                OdooStatusHold::withoutWorkspaceScope()->updateOrCreate(['product_id' => $product->id], ['workspace_id' => $workspace->id, 'reason' => $held->reason]);
            }

            return OdooWriteBackPushResult::skipped($held->reason);
        }
        if (! $dryRun) {
            OdooStatusHold::withoutWorkspaceScope()->where('product_id', $product->id)->delete();
        }

        $state = $this->adobeResolver->hasTrustedMagentoLink($product, $adobeAccount)
            ? 'in_magento'
            : 'saas_draft';

        $saasUrl = $this->saasUrlResolver->absoluteProductViewUrl($product);
        if ($saasUrl === null || $saasUrl === '') {
            return OdooWriteBackPushResult::skipped('saas_url_unresolvable');
        }

        if (! str_starts_with($saasUrl, 'https://')) {
            return OdooWriteBackPushResult::skipped('saas_url_not_https');
        }

        $payload = [
            'state' => $state,
            'magento_categories' => $magentoCategories,
            'saas_url' => $saasUrl,
        ];
        $payloadHash = $this->hasher->hash($payload);

        $lastHash = $this->operations->lastSuccessfulHash(
            (string) $workspace->id,
            (string) $sourceRecord->id,
            SourceWriteOperationType::SetStatus,
        );

        if ($lastHash === $payloadHash) {
            return OdooWriteBackPushResult::skipped('unchanged_payload');
        }

        if ($dryRun) {
            return new OdooWriteBackPushResult('dry_run', message: json_encode($payload, JSON_UNESCAPED_UNICODE));
        }

        $writer = $this->contextResolver->writerAccount($dataSource);
        if ($writer === null) {
            return OdooWriteBackPushResult::skipped('no_writer');
        }

        $writeSettings->assertWriterAccount($dataSource, $writer);

        $requestId = (string) Str::uuid();

        $journal = $this->operations->createPendingStatusWithNextStateVersion($sourceRecord, [
            'workspace_id' => $workspace->id,
            'data_source_id' => $dataSource->id,
            'source_record_id' => $sourceRecord->id,
            'product_id' => $product->id,
            'external_id' => $sourceRecord->external_id,
            'payload_hash' => $payloadHash,
            'intended_value' => $magentoCategories !== '' ? $magentoCategories : null,
            'state' => $state,
        ], $requestId);

        $stateVersion = (int) $journal->state_version;

        try {
            $call = $this->writeClient->call($writer, OdooWriteClient::METHOD_SET_STATUS, [
                'ids' => [(int) $sourceRecord->external_id],
                'request_id' => $requestId,
                'state' => $state,
                'state_version' => $stateVersion,
                'magento_categories' => $magentoCategories,
                'saas_url' => $saasUrl,
            ], $writeSettings->odooDatabase);
        } catch (\Throwable $throwable) {
            $attempts = $throwable instanceof OdooWriteCallException ? $throwable->attempts : 1;
            $this->failureFinalizer->finalizeFromThrowable($journal, $dataSource, $throwable, $attempts);

            return OdooWriteBackPushResult::completed($journal->fresh());
        }

        $normalized = $this->normalizer->normalize(OdooWriteClient::METHOD_SET_STATUS, $call->decoded);
        $status = match ($normalized->outcome) {
            OdooWriteNormalizedOutcome::Applied => SourceWriteOperationStatus::Applied,
            OdooWriteNormalizedOutcome::Unchanged => SourceWriteOperationStatus::Unchanged,
            OdooWriteNormalizedOutcome::Proposed => SourceWriteOperationStatus::Proposed,
            OdooWriteNormalizedOutcome::RejectedStale => SourceWriteOperationStatus::RejectedStale,
            OdooWriteNormalizedOutcome::RejectedInvalid => SourceWriteOperationStatus::RejectedInvalid,
            OdooWriteNormalizedOutcome::FailedProtocol => SourceWriteOperationStatus::Failed,
        };

        $this->failureFinalizer->save(
            $journal,
            $status,
            reason: $normalized->reason,
            attempts: $call->attempts,
            httpStatus: $call->httpStatus,
            appliedValue: $normalized->appliedValue ?? ($magentoCategories !== '' ? $magentoCategories : ''),
        );

        return OdooWriteBackPushResult::completed($journal->fresh());
    }
}
