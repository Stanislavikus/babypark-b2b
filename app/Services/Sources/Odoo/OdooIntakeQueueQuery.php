<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use Illuminate\Database\Eloquent\Builder;

final class OdooIntakeQueueQuery
{
    public const TAB_NEW = 'new';

    public const TAB_DISMISSED = 'dismissed';

    public const TAB_BASELINE = 'baseline';

    public const TAB_REMOTE_SKU_CHANGES = 'remote_sku_changes';

    public function base(DataSource $dataSource, string $tab): Builder
    {
        $query = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id);

        return match ($tab) {
            self::TAB_NEW => $query
                ->where('intake_state', SourceRecordIntakeState::Queued)
                ->whereNull('product_id')
                ->whereNull('product_variant_id')
                ->where('external_model', OdooProductReader::SCOPE_TEMPLATE),
            self::TAB_DISMISSED => $query
                ->where('intake_state', SourceRecordIntakeState::Dismissed)
                ->whereNull('product_id')
                ->whereNull('product_variant_id')
                ->where('external_model', OdooProductReader::SCOPE_TEMPLATE),
            self::TAB_BASELINE => $query
                ->where('intake_state', SourceRecordIntakeState::Baseline)
                ->whereNull('product_id')
                ->whereNull('product_variant_id')
                ->where('external_model', OdooProductReader::SCOPE_TEMPLATE),
            self::TAB_REMOTE_SKU_CHANGES => $query
                ->where(function (Builder $inner): void {
                    $inner->whereNotNull('product_id')->orWhereNotNull('product_variant_id');
                })
                ->where('source_snapshot->sku_remote_changed', true),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * @return list<SourceRecord>
     */
    public function variantRowsForTemplate(SourceRecord $templateRecord): array
    {
        if ($templateRecord->external_model !== OdooProductReader::SCOPE_TEMPLATE) {
            return [];
        }

        $count = (int) ($templateRecord->source_snapshot['variant_count'] ?? 1);

        if ($count <= 1) {
            return [];
        }

        return SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $templateRecord->workspace_id)
            ->where('data_source_id', $templateRecord->data_source_id)
            ->where('external_model', OdooProductReader::SCOPE_VARIANT)
            ->where('parent_external_id', $templateRecord->external_id)
            ->orderBy('external_id')
            ->get()
            ->all();
    }
}
