<?php

namespace App\Services\Sources\Records;

use App\Enums\SourceSyncCursorState;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SourceCursorStore
{
    /** Laravel retries the whole transaction on InnoDB deadlock (1213) up to this many attempts. */
    private const TRANSACTION_ATTEMPTS = 5;

    public function acquire(DataSource $dataSource, string $scope, int $ttlSeconds = 300): ?string
    {
        $this->ensureRowExists($dataSource, $scope);

        return DB::transaction(function () use ($dataSource, $scope, $ttlSeconds): ?string {
            $workspaceId = (string) $dataSource->workspace_id;
            $now = Carbon::now();

            $cursorRow = SourceSyncCursor::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('data_source_id', $dataSource->id)
                ->where('scope', $scope)
                ->lockForUpdate()
                ->first();

            if ($cursorRow === null) {
                return null;
            }

            if (
                $cursorRow->state === SourceSyncCursorState::AuthFailed
                || $cursorRow->state === SourceSyncCursorState::Paused
            ) {
                return null;
            }

            if (
                $cursorRow->lock_token !== null
                && $cursorRow->locked_until !== null
                && $cursorRow->locked_until->isFuture()
            ) {
                return null;
            }

            $token = Str::random(40);
            $cursorRow->fill([
                'state' => SourceSyncCursorState::Running,
                'last_attempt_at' => $now,
                'lock_token' => $token,
                'locked_until' => $now->copy()->addSeconds($ttlSeconds),
            ]);
            $cursorRow->save();

            return $token;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Creates the idle cursor row without holding InnoDB locks: a plain existence check first
     * (no INSERT IGNORE shared lock in the steady state), then INSERT IGNORE outside the locking
     * transaction (autocommit), so concurrent first acquires and steady-state acquires both
     * serialize on SELECT ... FOR UPDATE instead of deadlocking.
     */
    private function ensureRowExists(DataSource $dataSource, string $scope): void
    {
        $workspaceId = (string) $dataSource->workspace_id;

        $exists = SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSource->id)
            ->where('scope', $scope)
            ->exists();

        if ($exists) {
            return;
        }

        $now = Carbon::now();

        SourceSyncCursor::withoutWorkspaceScope()->insertOrIgnore([
            'id' => Str::uuid()->toString(),
            'workspace_id' => $workspaceId,
            'data_source_id' => $dataSource->id,
            'scope' => $scope,
            'state' => SourceSyncCursorState::Idle->value,
            'lock_token' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $cursor
     */
    public function advance(DataSource $dataSource, string $scope, string $token, ?array $cursor): bool
    {
        return DB::transaction(function () use ($dataSource, $scope, $token, $cursor): bool {
            $row = $this->lockScopedRow($dataSource, $scope);

            if ($row === null || $row->lock_token !== $token) {
                return false;
            }

            $now = Carbon::now();
            $row->fill([
                'cursor' => $cursor,
                'state' => SourceSyncCursorState::Idle,
                'last_success_at' => $now,
                'lock_token' => null,
                'locked_until' => null,
                'last_error_code' => null,
                'last_error_message' => null,
            ]);
            $row->save();

            return true;
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function fail(DataSource $dataSource, string $scope, string $token, string $code, string $message): bool
    {
        return DB::transaction(function () use ($dataSource, $scope, $token, $code, $message): bool {
            $row = $this->lockScopedRow($dataSource, $scope);

            if ($row === null || $row->lock_token !== $token) {
                return false;
            }

            $now = Carbon::now();
            $state = $code === 'auth_failed'
                ? SourceSyncCursorState::AuthFailed
                : SourceSyncCursorState::Error;

            $row->fill([
                'state' => $state,
                'last_error_at' => $now,
                'last_error_code' => mb_substr($code, 0, 64),
                'last_error_message' => mb_substr($message, 0, 500),
                'lock_token' => null,
                'locked_until' => null,
            ]);
            $row->save();

            return true;
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function resetReadPagination(DataSource $dataSource, string $scope): void
    {
        DB::transaction(function () use ($dataSource, $scope): void {
            $this->ensureRowExists($dataSource, $scope);
            $row = $this->lockScopedRow($dataSource, $scope);

            if ($row === null) {
                return;
            }

            if (
                $row->lock_token !== null
                && $row->locked_until !== null
                && $row->locked_until->isFuture()
            ) {
                return;
            }

            $row->fill([
                'cursor' => null,
                'lock_token' => null,
                'locked_until' => null,
            ]);

            if ($row->state !== SourceSyncCursorState::AuthFailed) {
                $row->state = SourceSyncCursorState::Idle;
            }

            $row->save();
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function resume(DataSource $dataSource, string $scope): void
    {
        DB::transaction(function () use ($dataSource, $scope): void {
            $row = $this->lockScopedRow($dataSource, $scope);

            if ($row === null) {
                return;
            }

            if ($row->state !== SourceSyncCursorState::AuthFailed) {
                return;
            }

            $row->state = SourceSyncCursorState::Idle;
            $row->save();
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>|null  $cursor
     */
    public function windowStart(?array $cursor, int $overlapSeconds = 600): ?Carbon
    {
        if ($cursor === null) {
            return null;
        }

        $writeDate = $cursor['write_date'] ?? null;

        if (! is_string($writeDate) || $writeDate === '') {
            return null;
        }

        return Carbon::parse($writeDate)->subSeconds($overlapSeconds);
    }

    public function overlapSecondsFor(DataSource $dataSource): int
    {
        $settings = $dataSource->settings;

        if (! is_array($settings)) {
            return 600;
        }

        $value = $settings['cursor_overlap_seconds'] ?? 600;

        return is_int($value) && $value >= 0 ? $value : 600;
    }

    private function findScoped(DataSource $dataSource, string $scope): ?SourceSyncCursor
    {
        return SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('scope', $scope)
            ->first();
    }

    private function lockScopedRow(DataSource $dataSource, string $scope): ?SourceSyncCursor
    {
        return SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('scope', $scope)
            ->lockForUpdate()
            ->first();
    }
}
