<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceRecordIntakeState;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;

final class OdooWriteBackGate
{
    public function skipReasonForCommon(
        DataSource $dataSource,
        OdooWriteSourceSettings $writeSettings,
        ?SourceRecord $sourceRecord,
        Product $product,
        bool $isAutomaticName = false,
    ): ?string {
        if (! $writeSettings->isOperational()) {
            return 'write_disabled';
        }

        if ($sourceRecord === null) {
            return 'no_odoo_link';
        }

        if ($sourceRecord->external_model !== 'product.template') {
            return 'not_template';
        }

        if ((string) $sourceRecord->workspace_id !== (string) $product->workspace_id
            || (string) $sourceRecord->workspace_id !== (string) $dataSource->workspace_id) {
            return 'workspace_mismatch';
        }

        $odooId = (int) $sourceRecord->external_id;
        // The automatic return has its own permission and does not widen the list for a button, a command or a status.
        $isAllowed = $isAutomaticName
            ? $writeSettings->returnsNameOf($odooId) && $sourceRecord->intake_state === SourceRecordIntakeState::Queued
            : $writeSettings->writeScope->allowsId($odooId);
        if (! $isAllowed) {
            return 'outside_write_scope';
        }

        return null;
    }

    public function prepStateAllowsName(SourceRecord $sourceRecord): bool
    {
        $snapshot = is_array($sourceRecord->source_snapshot) ? $sourceRecord->source_snapshot : [];

        return ($snapshot['prep_state'] ?? null) === 'prep';
    }
}
