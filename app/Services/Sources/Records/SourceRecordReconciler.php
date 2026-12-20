<?php

namespace App\Services\Sources\Records;

use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use Illuminate\Support\Facades\DB;

final class SourceRecordReconciler
{
    private const int LISTING_BATCH_SIZE = 200;

    /** Laravel retries each batch transaction on InnoDB deadlock (1213) up to this many attempts. */
    private const int TRANSACTION_ATTEMPTS = 5;

    /**
     * @param  iterable<string>  $seenExternalIds
     */
    public function applyFullListing(
        DataSource $dataSource,
        string $externalModel,
        iterable $seenExternalIds,
        bool $listingComplete,
        int $missingThreshold = 3,
    ): void {
        if (! $listingComplete) {
            return;
        }

        $seen = [];
        foreach ($seenExternalIds as $externalId) {
            $seen[(string) $externalId] = true;
        }

        $workspaceId = (string) $dataSource->workspace_id;

        $recordIds = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSource->id)
            ->where('external_model', $externalModel)
            ->orderBy('id')
            ->pluck('id');

        foreach ($recordIds->chunk(self::LISTING_BATCH_SIZE) as $idChunk) {
            DB::transaction(function () use ($workspaceId, $dataSource, $externalModel, $idChunk, $seen, $missingThreshold): void {
                SourceRecord::withoutWorkspaceScope()
                    ->where('workspace_id', $workspaceId)
                    ->where('data_source_id', $dataSource->id)
                    ->where('external_model', $externalModel)
                    ->whereIn('id', $idChunk->all())
                    ->lockForUpdate()
                    ->orderBy('id')
                    ->each(function (SourceRecord $record) use ($seen, $missingThreshold): void {
                        if (isset($seen[$record->external_id])) {
                            return;
                        }

                        $record->missing_streak = (int) $record->missing_streak + 1;

                        if ($record->missing_streak >= $missingThreshold) {
                            $record->source_state = SourceRecordState::Missing;
                        }

                        $record->save();
                    });
            }, self::TRANSACTION_ATTEMPTS);
        }
    }
}
