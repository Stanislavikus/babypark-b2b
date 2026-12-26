<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Models\DataSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class OdooIntakeSinceService
{
    /**
     * Ensures intake_since is initialized when unset (first read after source creation).
     *
     * @return string|bool|null ISO timestamp, 'all', or previously stored value
     */
    public function ensureInitialized(DataSource $dataSource): string|bool|null
    {
        return DB::transaction(function () use ($dataSource): string|bool|null {
            $locked = DataSource::withoutWorkspaceScope()
                ->whereKey($dataSource->id)
                ->lockForUpdate()
                ->firstOrFail();

            $settings = is_array($locked->settings) ? $locked->settings : [];

            if (array_key_exists('intake_since', $settings)) {
                return $settings['intake_since'];
            }

            $settings['intake_since'] = CarbonImmutable::now('UTC')->toIso8601String();
            $locked->settings = $settings;
            $locked->save();

            return $settings['intake_since'];
        });
    }

    /** The start of the shop's work with this source; null when every product counts as new or the start is not set. */
    public function boundary(string|bool|null $intakeSince): ?CarbonImmutable
    {
        return is_string($intakeSince) && $intakeSince !== '' && $intakeSince !== 'all'
            ? CarbonImmutable::parse($intakeSince)->utc()
            : null;
    }

    public function resolveForCreateDate(
        string|bool|null $intakeSince,
        ?CarbonImmutable $createDate,
    ): SourceRecordIntakeState {
        if ($intakeSince === 'all') {
            return SourceRecordIntakeState::Queued;
        }

        if ($intakeSince === null || ! is_string($intakeSince) || $createDate === null) {
            return SourceRecordIntakeState::Queued;
        }

        $boundary = CarbonImmutable::parse($intakeSince)->utc();

        return $createDate->lt($boundary)
            ? SourceRecordIntakeState::Baseline
            : SourceRecordIntakeState::Queued;
    }
}
