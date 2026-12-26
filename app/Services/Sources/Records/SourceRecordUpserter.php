<?php

namespace App\Services\Sources\Records;

use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceRecordOutcome;
use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SourceRecordUpserter
{
    /** Laravel retries the whole transaction on InnoDB deadlock (1213) up to this many attempts. */
    private const TRANSACTION_ATTEMPTS = 5;

    public function __construct(
        private readonly SourceRecordHasher $hasher,
        private readonly SourceRecordConflictDetector $conflictDetector,
    ) {}

    public function upsert(DataSource $dataSource, SourceRecordInput $input): SourceRecordUpsertResult
    {
        try {
            return DB::transaction(fn (): SourceRecordUpsertResult => $this->upsertWithinTransaction($dataSource, $input, false), self::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction(fn (): SourceRecordUpsertResult => $this->upsertWithinTransaction($dataSource, $input, true), self::TRANSACTION_ATTEMPTS);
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
                'intake_state' => $input->intakeStateOnCreate ?? SourceRecordIntakeState::Queued,
            ]);

            $this->conflictDetector->applyToRecord($record->fresh());

            return new SourceRecordUpsertResult(SourceRecordOutcome::Created, $record->fresh());
        }

        $previousState = $record->source_state instanceof SourceRecordState
            ? $record->source_state
            : SourceRecordState::from((string) $record->source_state);

        $previousHash = $record->source_hash;
        $hashChanged = $previousHash !== $hash;
        $previousSku = $record->sku;
        $previousBarcode = $record->barcode;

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

        $this->applySourceStateTransition($record, $previousState, $input->active);

        $record->save();

        $outcome = $this->resolveOutcome($previousState, $input->active, $hashChanged, $input->suppressChangeOutcome);

        $freshRecord = $record->fresh();
        $this->conflictDetector->applyToRecord($freshRecord);

        $stateChanged = $previousState !== $freshRecord->source_state;
        if (
            $previousSku !== $freshRecord->sku
            || $previousBarcode !== $freshRecord->barcode
            || $stateChanged
        ) {
            $this->conflictDetector->reapplyPeersForIdentifierKeys(
                $workspaceId,
                (string) $dataSource->id,
                $input->externalModel,
                (string) $freshRecord->id,
                [$previousSku, $freshRecord->sku],
                [$previousBarcode, $freshRecord->barcode],
            );
        }

        return new SourceRecordUpsertResult($outcome, $freshRecord);
    }

    /**
     * Applies source_state for an existing record from the incoming active flag.
     *
     * - active + active=true → active
     * - active + active=false → archived (outcome Archived)
     * - missing + active=true → active (outcome Restored)
     * - missing + active=false → archived (outcome Archived)
     * - archived + active=true → active (outcome Restored)
     * - archived + active=false → archived
     */
    private function applySourceStateTransition(
        SourceRecord $record,
        SourceRecordState $previousState,
        bool $active,
    ): void {
        if ($active) {
            if ($previousState !== SourceRecordState::Active) {
                $record->source_state = SourceRecordState::Active;
            }

            return;
        }

        if (
            $previousState === SourceRecordState::Active
            || $previousState === SourceRecordState::Missing
        ) {
            $record->source_state = SourceRecordState::Archived;
        }
    }

    private function resolveOutcome(
        SourceRecordState $previousState,
        bool $active,
        bool $hashChanged,
        bool $suppressChangeOutcome = false,
    ): SourceRecordOutcome {
        if ($active && ($previousState === SourceRecordState::Archived || $previousState === SourceRecordState::Missing)) {
            return SourceRecordOutcome::Restored;
        }

        if (
            ! $active
            && ($previousState === SourceRecordState::Active || $previousState === SourceRecordState::Missing)
        ) {
            return SourceRecordOutcome::Archived;
        }

        if ($hashChanged && ! $suppressChangeOutcome) {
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
