<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Models\SourceRecord;
use App\Models\SourceWriteOperation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OdooWriteOperationRepository
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createPendingStatusWithNextStateVersion(
        SourceRecord $sourceRecord,
        array $attributes,
        string $requestId,
    ): SourceWriteOperation {
        return DB::transaction(function () use ($sourceRecord, $attributes, $requestId): SourceWriteOperation {
            SourceRecord::withoutWorkspaceScope()
                ->whereKey($sourceRecord->id)
                ->where('workspace_id', $sourceRecord->workspace_id)
                ->lockForUpdate()
                ->firstOrFail();

            $max = SourceWriteOperation::withoutWorkspaceScope()
                ->where('workspace_id', $sourceRecord->workspace_id)
                ->where('source_record_id', $sourceRecord->id)
                ->where('operation', SourceWriteOperationType::SetStatus)
                ->max('state_version');

            $stateVersion = ((int) $max) + 1;

            return SourceWriteOperation::withoutWorkspaceScope()->create([
                ...$attributes,
                'id' => (string) Str::uuid(),
                'request_id' => $requestId,
                'operation' => SourceWriteOperationType::SetStatus,
                'state_version' => $stateVersion,
                'status' => SourceWriteOperationStatus::Pending,
                'attempts' => 0,
                'requested_at' => Carbon::now(),
            ]);
        });
    }

    public function peekNextStateVersion(SourceRecord $sourceRecord): int
    {
        return (int) DB::transaction(function () use ($sourceRecord): int {
            SourceRecord::withoutWorkspaceScope()
                ->whereKey($sourceRecord->id)
                ->where('workspace_id', $sourceRecord->workspace_id)
                ->lockForUpdate()
                ->firstOrFail();

            $max = SourceWriteOperation::withoutWorkspaceScope()
                ->where('workspace_id', $sourceRecord->workspace_id)
                ->where('source_record_id', $sourceRecord->id)
                ->where('operation', SourceWriteOperationType::SetStatus)
                ->max('state_version');

            return ((int) $max) + 1;
        });
    }

    public function lastSuccessfulHash(
        string $workspaceId,
        string $sourceRecordId,
        SourceWriteOperationType $operation,
    ): ?string {
        $row = SourceWriteOperation::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('source_record_id', $sourceRecordId)
            ->where('operation', $operation)
            ->whereIn('status', [
                SourceWriteOperationStatus::Applied,
                SourceWriteOperationStatus::Unchanged,
            ])
            ->orderByDesc('completed_at')
            ->orderByDesc('created_at')
            ->first();

        return $row?->payload_hash;
    }

    public function findOwnWriteNameMatch(
        string $workspaceId,
        string $sourceRecordId,
        string $odooName,
    ): ?SourceWriteOperation {
        return SourceWriteOperation::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('source_record_id', $sourceRecordId)
            ->where('operation', SourceWriteOperationType::SetName)
            ->whereIn('status', [
                SourceWriteOperationStatus::Pending,
                SourceWriteOperationStatus::Applied,
                SourceWriteOperationStatus::Unchanged,
            ])
            ->where(function ($query) use ($odooName): void {
                $query->where('intended_value', $odooName)
                    ->orWhere('applied_value', $odooName);
            })
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createPending(array $attributes, string $requestId): SourceWriteOperation
    {
        return SourceWriteOperation::withoutWorkspaceScope()->create([
            ...$attributes,
            'id' => (string) Str::uuid(),
            'request_id' => $requestId,
            'status' => SourceWriteOperationStatus::Pending,
            'attempts' => 0,
            'requested_at' => Carbon::now(),
        ]);
    }

    public function markStalePendingFailed(int $olderThanMinutes = 10): int
    {
        $threshold = Carbon::now()->subMinutes($olderThanMinutes);

        return SourceWriteOperation::withoutWorkspaceScope()
            ->where('status', SourceWriteOperationStatus::Pending)
            ->where('requested_at', '<', $threshold)
            ->update([
                'status' => SourceWriteOperationStatus::Failed,
                'reason' => 'pending_timeout',
                'completed_at' => Carbon::now(),
            ]);
    }
}
