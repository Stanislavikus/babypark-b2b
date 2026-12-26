<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Services\Sources\Odoo\Write\OdooWriteBackEchoSuppressor;
use App\Services\Sources\Records\SourceRecordInput;

final class OdooSourceRecordUpsertPreparer
{
    public function __construct(
        private readonly OdooWriteBackEchoSuppressor $echoSuppressor,
    ) {}

    public function prepare(DataSource $dataSource, SourceRecordInput $input): SourceRecordInput
    {
        $existing = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('external_model', $input->externalModel)
            ->where('external_id', $input->externalId)
            ->first();

        if ($existing === null) {
            return $input;
        }

        $input = $this->echoSuppressor->apply($existing, $input);

        $platformSku = $this->linkedPlatformSku($existing);

        if ($platformSku === null) {
            return $input;
        }

        $incomingSku = $input->sku;

        if ($incomingSku === null || $incomingSku === '') {
            return $input;
        }

        if (mb_strtolower(trim($incomingSku)) === mb_strtolower(trim($platformSku))) {
            return $input;
        }

        $significant = $input->significantFields;
        $significant['sku_remote_changed'] = true;

        $snapshot = $input->snapshot;
        $snapshot['sku_remote_changed'] = true;

        return SourceRecordInput::make(
            externalModel: $input->externalModel,
            externalId: $input->externalId,
            externalUid: $input->externalUid,
            parentExternalId: $input->parentExternalId,
            sku: $input->sku,
            barcode: $input->barcode,
            active: $input->active,
            updatedAt: $input->updatedAt,
            significantFields: $significant,
            snapshot: $snapshot,
            hashExcludeKeys: $input->hashExcludeKeys,
            intakeStateOnCreate: $input->intakeStateOnCreate,
        );
    }

    private function linkedPlatformSku(SourceRecord $record): ?string
    {
        if ($record->product_variant_id !== null) {
            $variant = ProductVariant::withoutWorkspaceScope()->find($record->product_variant_id);

            return $variant?->sku;
        }

        if ($record->product_id !== null) {
            $product = Product::withoutWorkspaceScope()->find($record->product_id);

            return $product?->sku;
        }

        return null;
    }
}
