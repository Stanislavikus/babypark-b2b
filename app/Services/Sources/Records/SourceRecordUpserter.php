<?php

namespace App\Services\Sources\Records;

use App\Enums\SourceRecordOutcome;
use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SourceRecordUpserter
{
    public function __construct(
        private readonly SourceRecordHasher $hasher,
        private readonly SourceRecordConflictDetector $conflictDetector,
    ) {}

    public function upsert(DataSource $dataSource, SourceRecordInput $input): SourceRecordUpsertResult
    {
        try {
            return DB::transaction(fn (): SourceRecordUpsertResult => $this->upsertWithinTransaction($dataSource, $input, false));
        } catch (UniqueConstraintViolationException) {
            return DB::transaction(fn (): SourceRecordUpsertResult => $this->upsertWithinTransaction($dataSource, $input, true));
        }
    }

    private function upsertWithinTransaction(
        DataSource $dataSource,
        SourceRecordInput $input,
        bool $mustExist,
    ): SourceRecordUpsertResult {
        $workspaceId = (string) $dataSource->workspace_id;
        $now = Carbon::now();

        $hash = $this->hasher->hash($input->significantFields, $input->hashExcludeKeys);
        $targetState = $input->active ? SourceRecordState::Active : SourceRecordState::Archived;

        $record = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSource->id)
            ->where('external_model', $input->externalModel)
            ->where('external_id', $input->externalId)
            ->lockForUpdate()
            ->first();

        if ($record === null && $mustExist) {
            $record = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('data_source_id', $dataSource->id)
                ->where('external_model', $input->externalModel)
                ->where('external_id', $input->externalId)
                ->lockForUpdate()
                ->firstOrFail();
        }

        if ($record === null) {
            $record = SourceRecord::withoutWorkspaceScope()->create([
                'workspace_id' => $workspaceId,
                'data_source_id' => $dataSource->id,
                'external_model' => $input->externalModel,
                'external_id' => $input->externalId,
                'external_uid' => $input->externalUid,
                'parent_external_id' => $input->parentExternalId,
                'sku' => $this->normalizedSku($input->sku),
                'barcode' => $this->normalizedBarcode($input->barcode),
                'source_state' => $targetState,
                'source_updated_at' => $input->updatedAt,
                'source_hash' => $hash,
                'source_snapshot' => $input->snapshot,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'last_synced_at' => $now,
                'missing_streak' => 0,
            ]);

            $this->conflictDetector->applyToRecord($record->fresh());

            return new SourceRecordUpsertResult(SourceRecordOutcome::Created, $record->fresh());
        }

        $previousState = $record->source_state instanceof SourceRecordState
            ? $record->source_state
            : SourceRecordState::from((string) $record->source_state);

        $previousHash = $record->source_hash;
        $hashChanged = $previousHash !== $hash;

        $record->fill([
            'external_uid' => $input->externalUid,
            'parent_external_id' => $input->parentExternalId,
            'sku' => $this->normalizedSku($input->sku),
            'barcode' => $this->normalizedBarcode($input->barcode),
            'last_seen_at' => $now,
            'last_synced_at' => $now,
            'missing_streak' => 0,
        ]);

        if ($hashChanged) {
            $record->source_hash = $hash;
            $record->source_snapshot = $input->snapshot;
            $record->source_updated_at = $input->updatedAt;
        }

        if ($previousState === SourceRecordState::Missing || $previousState === SourceRecordState::Archived) {
            if ($input->active) {
                $record->source_state = SourceRecordState::Active;
            }
        } elseif ($input->active) {
            $record->source_state = SourceRecordState::Active;
        } else {
            $record->source_state = SourceRecordState::Archived;
        }

        $record->save();

        $outcome = $this->resolveOutcome($previousState, $input->active, $hashChanged);

        $this->conflictDetector->applyToRecord($record->fresh());

        return new SourceRecordUpsertResult($outcome, $record->fresh());
    }

    private function resolveOutcome(
        SourceRecordState $previousState,
        bool $active,
        bool $hashChanged,
    ): SourceRecordOutcome {
        if ($active && ($previousState === SourceRecordState::Archived || $previousState === SourceRecordState::Missing)) {
            return SourceRecordOutcome::Restored;
        }

        if (! $active && $previousState === SourceRecordState::Active) {
            return SourceRecordOutcome::Archived;
        }

        if ($hashChanged) {
            return SourceRecordOutcome::Changed;
        }

        return SourceRecordOutcome::Unchanged;
    }

    private function normalizedSku(?string $sku): ?string
    {
        if ($sku === null) {
            return null;
        }

        $trimmed = trim($sku);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizedBarcode(?string $barcode): ?string
    {
        if ($barcode === null) {
            return null;
        }

        $trimmed = trim($barcode);

        return $trimmed === '' ? null : $trimmed;
    }
}
