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
    public function acquire(DataSource $dataSource, string $scope, int $ttlSeconds = 300): ?string
    {
        return DB::transaction(function () use ($dataSource, $scope, $ttlSeconds): ?string {
            $workspaceId = (string) $dataSource->workspace_id;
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

            $cursorRow = SourceSyncCursor::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('data_source_id', $dataSource->id)
                ->where('scope', $scope)
                ->lockForUpdate()
                ->first();

            if ($cursorRow === null) {
                $token = Str::random(40);

                SourceSyncCursor::withoutWorkspaceScope()->create([
                    'workspace_id' => $workspaceId,
                    'data_source_id' => $dataSource->id,
                    'scope' => $scope,
                    'state' => SourceSyncCursorState::Running,
                    'last_attempt_at' => $now,
                    'lock_token' => $token,
                    'locked_until' => $now->copy()->addSeconds($ttlSeconds),
                ]);

                return $token;
            }

            if ($cursorRow->state === SourceSyncCursorState::AuthFailed) {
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
        });
    }

    /**
     * @param  array<string, mixed>|null  $cursor
     */
    public function advance(DataSource $dataSource, string $scope, string $token, ?array $cursor): bool
    {
        $row = $this->findScoped($dataSource, $scope);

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
    }

    public function fail(DataSource $dataSource, string $scope, string $token, string $code, string $message): bool
    {
        $row = $this->findScoped($dataSource, $scope);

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
    }

    public function resume(DataSource $dataSource, string $scope): void
    {
        $row = $this->findScoped($dataSource, $scope);

        if ($row === null) {
            return;
        }

        if ($row->state !== SourceSyncCursorState::AuthFailed) {
            return;
        }

        $row->state = SourceSyncCursorState::Idle;
        $row->save();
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
}
