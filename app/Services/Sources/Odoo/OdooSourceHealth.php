<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceRecordState;
use App\Enums\SourceSyncCursorState;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use Carbon\CarbonImmutable;

final class OdooSourceHealth
{
    public function for(DataSource $dataSource): OdooSourceHealthReport
    {
        $account = $this->resolveAccount($dataSource);

        if ($account === null) {
            return $this->reportWithAccountMissing($dataSource);
        }

        $settings = OdooSourceSettings::from($dataSource, $account);

        $rows = SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->get()->keyBy('scope');

        $scopes = [];
        foreach ([OdooProductReader::SCOPE_TEMPLATE, OdooProductReader::SCOPE_VARIANT, 'product.template:reconcile', 'product.product:reconcile', OdooImportLagCheck::SCOPE] as $scope) {
            $scopes[$scope] = $this->scopeHealth($rows->get($scope));
        }

        $keyWarnings = $this->keyWarnings($settings->keyExpiresAt);

        $recordCountsByState = [];
        foreach (SourceRecordState::cases() as $state) {
            $recordCountsByState[$state->value] = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('source_state', $state)
                ->count();
        }

        $recordCountsByIntake = [];
        foreach (SourceRecordIntakeState::cases() as $intake) {
            $recordCountsByIntake[$intake->value] = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('intake_state', $intake)
                ->count();
        }

        return new OdooSourceHealthReport(
            scopes: $scopes,
            keyExpiresAt: $settings->keyExpiresAt,
            keyWarnings: $keyWarnings,
            recordCountsByState: $recordCountsByState,
            recordCountsByIntakeState: $recordCountsByIntake,
            accountStatus: 'ok',
        );
    }

    private function resolveAccount(DataSource $dataSource): ?ConnectorAccount
    {
        try {
            $settings = OdooSourceSettings::from($dataSource);
        } catch (\Throwable) {
            return null;
        }

        return ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($settings->connectorAccountId)
            ->where('workspace_id', $dataSource->workspace_id)
            ->first();
    }

    private function reportWithAccountMissing(DataSource $dataSource): OdooSourceHealthReport
    {
        $recordCountsByState = [];
        foreach (SourceRecordState::cases() as $state) {
            $recordCountsByState[$state->value] = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('source_state', $state)
                ->count();
        }

        $recordCountsByIntake = [];
        foreach (SourceRecordIntakeState::cases() as $intake) {
            $recordCountsByIntake[$intake->value] = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('intake_state', $intake)
                ->count();
        }

        return new OdooSourceHealthReport(
            scopes: [],
            keyExpiresAt: null,
            keyWarnings: [],
            recordCountsByState: $recordCountsByState,
            recordCountsByIntakeState: $recordCountsByIntake,
            accountStatus: 'account_missing',
        );
    }

    private function scopeHealth(?SourceSyncCursor $row): array
    {
        if ($row === null) {
            return ['state' => 'ok'];
        }

        $state = $row->state instanceof SourceSyncCursorState ? $row->state->value : (string) $row->state;
        $mapped = match ($state) {
            SourceSyncCursorState::AuthFailed->value => 'auth_failed',
            SourceSyncCursorState::Paused->value => 'error',
            SourceSyncCursorState::Error->value => $row->last_error_code === 'reconcile_shrink_suspected'
                ? 'reconcile_shrink_suspected'
                : ($row->last_error_code !== null && str_starts_with($row->last_error_code, 'forbidden:') ? 'forbidden' : 'error'),
            default => 'ok',
        };

        $cursor = is_array($row->cursor) ? $row->cursor : [];

        $payload = [
            'state' => $mapped,
            'last_success_at' => $row->last_success_at?->toIso8601String(),
            'last_error_at' => $row->last_error_at?->toIso8601String(),
        ];

        if ($mapped === 'error' && $row->last_error_code === OdooImportLagCheck::BEHIND) {
            $payload['import_behind'] = true;
        }

        if (($cursor['read_scope_limit_reached'] ?? false) === true) {
            $payload['read_scope_limit_reached'] = true;
        }

        if (
            $row->last_error_at !== null
            && $row->last_error_code !== OdooImportLagCheck::BEHIND
            && ($row->last_success_at === null || $row->last_error_at->gt($row->last_success_at))
            && $row->last_error_at->lte(now()->subHours(3))
        ) {
            $payload['failing_since'] = $row->last_error_at->toIso8601String();
        }

        return $payload;
    }

    /**
     * @return list<string>
     */
    private function keyWarnings(?string $keyExpiresAt): array
    {
        if ($keyExpiresAt === null || $keyExpiresAt === '') {
            return [];
        }

        $expires = CarbonImmutable::parse($keyExpiresAt)->startOfDay();
        $today = CarbonImmutable::now()->startOfDay();
        $days = $today->diffInDays($expires, false);

        if ($days < 0) {
            return ['expired'];
        }

        $warnings = [];
        foreach ([14, 7, 1] as $threshold) {
            if ($days <= $threshold) {
                $warnings[] = (string) $threshold;
            }
        }

        return $warnings;
    }

    public function queuedUnlinkedCount(DataSource $dataSource): int
    {
        return SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('intake_state', SourceRecordIntakeState::Queued)
            ->whereNull('product_id')
            ->whereNull('product_variant_id')
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->count();
    }

    public function dismissedCount(DataSource $dataSource): int
    {
        return SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('intake_state', SourceRecordIntakeState::Dismissed)
            ->count();
    }

    public function openConflictCount(DataSource $dataSource): int
    {
        return SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->whereNotNull('conflict_code')
            ->where('intake_state', SourceRecordIntakeState::Queued)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->whereNull('product_id')
            ->whereNull('product_variant_id')
            ->count();
    }

    public function chipStatus(DataSource $dataSource, OdooSourceHealthReport $report): string
    {
        if (! (bool) ($dataSource->settings['reading_verified'] ?? false)) {
            return 'never_started';
        }

        if (! $dataSource->is_active) {
            return 'paused';
        }

        foreach ($report->scopes as $scopeHealth) {
            $state = $scopeHealth['state'] ?? 'ok';

            if ($state === 'auth_failed' || $state === 'error' || $state === 'forbidden' || $state === 'reconcile_shrink_suspected') {
                return 'error';
            }
        }

        return $this->silentHours($dataSource) === null ? 'ok' : 'error';
    }

    /** Hours without a successful read when the schedule should have made several; null while reads go on. */
    public function silentHours(DataSource $dataSource): ?int
    {
        $last = $this->lastSuccessfulReadAt($dataSource);
        $interval = max(1, (int) ($dataSource->settings['read_interval_minutes'] ?? 15));
        if (! $dataSource->is_active || $last === null || $last->gt(CarbonImmutable::now()->subMinutes(max(120, 4 * $interval)))) {
            return null;
        }

        return (int) $last->diffInHours(CarbonImmutable::now());
    }

    /** A light answer for the menu: whether a person should open the page of the source. */
    public function needsAttention(DataSource $dataSource): bool
    {
        return (bool) ($dataSource->settings['reading_verified'] ?? false)
            && $dataSource->is_active
            && ($this->silentHours($dataSource) !== null || SourceSyncCursor::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->whereIn('state', [SourceSyncCursorState::AuthFailed, SourceSyncCursorState::Error, SourceSyncCursorState::Paused])
                ->exists());
    }

    public function nextScheduledReadAt(DataSource $dataSource): ?CarbonImmutable
    {
        $settings = is_array($dataSource->settings) ? $dataSource->settings : [];
        $interval = $settings['read_interval_minutes'] ?? 30;

        if (! is_int($interval) || $interval < 1) {
            $interval = 30;
        }

        $latest = null;

        foreach ([OdooProductReader::SCOPE_TEMPLATE, OdooProductReader::SCOPE_VARIANT] as $scope) {
            $row = SourceSyncCursor::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('scope', $scope)
                ->first();

            $success = $row?->last_success_at;

            if ($success !== null && ($latest === null || $success->gt($latest))) {
                $latest = $success;
            }
        }

        if ($latest === null) {
            return null;
        }

        return CarbonImmutable::parse($latest)->addMinutes($interval);
    }

    public function lastSuccessfulReadAt(DataSource $dataSource): ?CarbonImmutable
    {
        $latest = null;

        foreach ([OdooProductReader::SCOPE_TEMPLATE, OdooProductReader::SCOPE_VARIANT] as $scope) {
            $row = SourceSyncCursor::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('scope', $scope)
                ->first();

            $success = $row?->last_success_at;

            if ($success !== null && ($latest === null || $success->gt($latest))) {
                $latest = $success;
            }
        }

        return $latest !== null ? CarbonImmutable::parse($latest) : null;
    }
}
