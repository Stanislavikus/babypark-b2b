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
        $snapshot = is_array($record->source_snapshot) ? $record->source_snapshot : [];
        $variantCount = $snapshot['variant_count'] ?? null;

        if (is_int($variantCount) && $variantCount > 1) {
            return null;
        }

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

    /**
     * @param  list<?string>  $skus
     * @param  list<?string>  $barcodes
     */
    public function reapplyPeersForIdentifierKeys(
        string $workspaceId,
        string $dataSourceId,
        string $externalModel,
        string $excludingRecordId,
        array $skus,
        array $barcodes,
    ): void {
        $normalizedSkus = [];
        foreach ($skus as $sku) {
            if ($sku !== null && $sku !== '') {
                $normalizedSkus[$sku] = true;
            }
        }

        $normalizedBarcodes = [];
        foreach ($barcodes as $barcode) {
            if ($barcode !== null && $barcode !== '') {
                $normalizedBarcodes[$barcode] = true;
            }
        }

        if ($normalizedSkus === [] && $normalizedBarcodes === []) {
            return;
        }

        $peerIds = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSourceId)
            ->where('external_model', $externalModel)
            ->where('id', '!=', $excludingRecordId)
            ->where(function ($query) use ($normalizedSkus, $normalizedBarcodes): void {
                $added = false;

                if ($normalizedSkus !== []) {
                    $query->whereIn('sku', array_keys($normalizedSkus));
                    $added = true;
                }

                if ($normalizedBarcodes !== []) {
                    if ($added) {
                        $query->orWhereIn('barcode', array_keys($normalizedBarcodes));
                    } else {
                        $query->whereIn('barcode', array_keys($normalizedBarcodes));
                    }
                }
            })
            ->lockForUpdate()
            ->pluck('id');

        foreach ($peerIds as $peerId) {
            $peer = SourceRecord::withoutWorkspaceScope()->whereKey($peerId)->first();

            if ($peer !== null) {
                $this->applyToRecord($peer);
            }
        }
    }
}
