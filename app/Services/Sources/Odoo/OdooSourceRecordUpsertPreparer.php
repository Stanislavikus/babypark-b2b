<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Services\Sources\Records\SourceRecordInput;

final class OdooSourceRecordUpsertPreparer
{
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

        $incomingSku = $input->sku;
        $storedSku = $existing->sku;

        if ($incomingSku === null || $storedSku === null || $incomingSku === $storedSku) {
            return $input;
        }

        $significant = $input->significantFields;
        $significant['odoo_default_code'] = $incomingSku;
        $significant['sku_remote_changed'] = true;

        $snapshot = $input->snapshot;
        $snapshot['odoo_default_code'] = $incomingSku;
        $snapshot['sku_remote_changed'] = true;

        return SourceRecordInput::make(
            externalModel: $input->externalModel,
            externalId: $input->externalId,
            externalUid: $input->externalUid,
            parentExternalId: $input->parentExternalId,
            sku: $storedSku,
            barcode: $input->barcode,
            active: $input->active,
            updatedAt: $input->updatedAt,
            significantFields: $significant,
            snapshot: $snapshot,
            hashExcludeKeys: $input->hashExcludeKeys,
            intakeStateOnCreate: $input->intakeStateOnCreate,
        );
    }
}
