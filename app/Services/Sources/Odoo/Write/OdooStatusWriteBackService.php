<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Filament\Resources\ProductResource;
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
        private readonly OdooWriteAuthDisabler $authDisabler,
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

        $adobeAccount = $this->adobeResolver->primaryAdobeAccount($product);
        if ($adobeAccount === null) {
            return OdooWriteBackPushResult::skipped('no_adobe_account');
        }

        $state = $this->adobeResolver->hasTrustedMagentoLink($product, $adobeAccount)
            ? 'in_magento'
            : 'saas_draft';

        try {
            $saasUrl = ProductResource::getUrl('view', ['record' => $product], panel: 'admin', absolute: true);
        } catch (\Throwable) {
            return OdooWriteBackPushResult::skipped('saas_url_unresolvable');
        }

        if (! str_starts_with($saasUrl, 'https://')) {
            return OdooWriteBackPushResult::skipped('saas_url_not_https');
        }

        $magentoCategories = $this->categoryFormatter->formatForProduct($adobeAccount, $product);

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

        $stateVersion = $this->operations->nextStateVersion($sourceRecord);
        $requestId = (string) Str::uuid();

        $journal = $this->operations->createPending([
            'workspace_id' => $workspace->id,
            'data_source_id' => $dataSource->id,
            'source_record_id' => $sourceRecord->id,
            'product_id' => $product->id,
            'external_id' => $sourceRecord->external_id,
            'operation' => SourceWriteOperationType::SetStatus,
            'payload_hash' => $payloadHash,
            'intended_value' => $magentoCategories !== '' ? $magentoCategories : null,
            'state' => $state,
            'state_version' => $stateVersion,
        ], $requestId);

        try {
            $decoded = $this->writeClient->call($writer, OdooWriteClient::METHOD_SET_STATUS, [
                'ids' => [(int) $sourceRecord->external_id],
                'request_id' => $requestId,
                'state' => $state,
                'state_version' => $stateVersion,
                'magento_categories' => $magentoCategories,
                'saas_url' => $saasUrl,
            ], $writeSettings->odooDatabase);
        } catch (OdooAuthException|OdooForbiddenException $exception) {
            $this->authDisabler->disableWrite($dataSource, $exception instanceof OdooAuthException ? 'auth' : 'forbidden');
            $this->finalize($journal, SourceWriteOperationStatus::Failed, reason: 'auth', httpStatus: $exception instanceof OdooAuthException ? 401 : 403);

            return OdooWriteBackPushResult::completed($journal->fresh());
        } catch (\Throwable) {
            $this->finalize($journal, SourceWriteOperationStatus::Failed, reason: 'transport');

            return OdooWriteBackPushResult::completed($journal->fresh());
        }

        $normalized = $this->normalizer->normalize(OdooWriteClient::METHOD_SET_STATUS, $decoded);
        $status = match ($normalized->outcome) {
            OdooWriteNormalizedOutcome::Applied => SourceWriteOperationStatus::Applied,
            OdooWriteNormalizedOutcome::Unchanged => SourceWriteOperationStatus::Unchanged,
            OdooWriteNormalizedOutcome::Proposed => SourceWriteOperationStatus::Proposed,
            OdooWriteNormalizedOutcome::RejectedStale => SourceWriteOperationStatus::RejectedStale,
            OdooWriteNormalizedOutcome::RejectedInvalid => SourceWriteOperationStatus::RejectedInvalid,
            OdooWriteNormalizedOutcome::FailedProtocol => SourceWriteOperationStatus::Failed,
        };

        $this->finalize(
            $journal,
            $status,
            reason: $normalized->reason,
            appliedValue: $normalized->appliedValue ?? ($magentoCategories !== '' ? $magentoCategories : ''),
        );

        return OdooWriteBackPushResult::completed($journal->fresh());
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
