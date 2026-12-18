<?php

namespace App\Services\Sources\Records;

use App\Enums\SourceRecordState;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;

final class SourceRecordConflictDetector
{
    public function applyToRecord(SourceRecord $record): void
    {
        $code = $this->resolveConflictCode($record);

        if ($record->conflict_code !== $code) {
            $record->conflict_code = $code;
            $record->save();
        }

        $this->refreshDuplicateConflicts($record);
    }

    private function resolveConflictCode(SourceRecord $record): ?string
    {
        $sku = $record->sku;
        $barcode = $record->barcode;
        $workspaceId = (string) $record->workspace_id;
        $dataSourceId = (string) $record->data_source_id;
        $recordId = (string) $record->id;

        if ($sku === null || $sku === '') {
            return 'sku_missing';
        }

        $skuDuplicate = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSourceId)
            ->where('source_state', SourceRecordState::Active)
            ->where('id', '!=', $recordId)
            ->where('sku', $sku)
            ->exists();

        if ($skuDuplicate) {
            return 'sku_duplicate';
        }

        if ($this->skuExistsOnUnlinkedPlatformSubject($record, $sku)) {
            return 'sku_exists_in_platform';
        }

        if ($barcode !== null && $barcode !== '') {
            $eanDuplicate = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('data_source_id', $dataSourceId)
                ->where('source_state', SourceRecordState::Active)
                ->where('id', '!=', $recordId)
                ->where('barcode', $barcode)
                ->exists();

            if ($eanDuplicate) {
                return 'ean_duplicate';
            }
        }

        return null;
    }

    private function skuExistsOnUnlinkedPlatformSubject(SourceRecord $record, string $sku): bool
    {
        $workspaceId = (string) $record->workspace_id;
        $normalized = mb_strtolower($sku);

        $productMatch = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereRaw('LOWER(sku) = ?', [$normalized])
            ->when($record->product_id !== null, fn ($query) => $query->where('id', '!=', $record->product_id))
            ->exists();

        if ($productMatch) {
            return true;
        }

        return ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereRaw('LOWER(sku) = ?', [$normalized])
            ->when($record->product_variant_id !== null, fn ($query) => $query->where('id', '!=', $record->product_variant_id))
            ->exists();
    }

    private function refreshDuplicateConflicts(SourceRecord $record): void
    {
        if (! in_array($record->conflict_code, ['sku_duplicate', 'ean_duplicate'], true)) {
            return;
        }

        $workspaceId = (string) $record->workspace_id;
        $dataSourceId = (string) $record->data_source_id;

        $peers = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSourceId)
            ->where('source_state', SourceRecordState::Active)
            ->where('id', '!=', $record->id)
            ->when(
                $record->conflict_code === 'sku_duplicate' && $record->sku !== null,
                fn ($query) => $query->where('sku', $record->sku),
                fn ($query) => $query->where('barcode', $record->barcode),
            )
            ->get();

        foreach ($peers as $peer) {
            $peerCode = $this->resolveConflictCode($peer);
            if ($peer->conflict_code !== $peerCode) {
                $peer->conflict_code = $peerCode;
                $peer->save();
            }
        }
    }

    public function reapplyForDataSource(string $workspaceId, string $dataSourceId): void
    {
        SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSourceId)
            ->orderBy('id')
            ->each(fn (SourceRecord $record) => $this->applyToRecord($record));
    }
}
