<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Enums\SourceSyncCursorState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooSourceSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class SourcesOdooReadDueCommand extends Command
{
    protected $signature = 'sources:odoo-read-due';

    protected $description = 'Dispatch Odoo read jobs for sources past their read interval.';

    public function handle(): int
    {
        DataSource::withoutWorkspaceScope()
            ->where('type', DataSourceType::Odoo)
            ->where('is_active', true)
            ->orderBy('id')
            ->each(function (DataSource $source): void {
                if ($this->shouldSkip($source)) {
                    return;
                }

                try {
                    $settings = OdooSourceSettings::from($source);
                } catch (\Throwable) {
                    return;
                }

                $due = $this->isDue($source, $settings->readIntervalMinutes);

                if ($due) {
                    OdooReadJob::dispatch((string) $source->id);
                }
            });

        return self::SUCCESS;
    }

    private function shouldSkip(DataSource $source): bool
    {
        try {
            $settings = OdooSourceSettings::from($source);
        } catch (\Throwable) {
            return true;
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($settings->connectorAccountId)
            ->where('workspace_id', $source->workspace_id)
            ->where('is_enabled', true)
            ->exists();

        if (! $account) {
            return true;
        }

        return SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->whereIn('state', [SourceSyncCursorState::AuthFailed, SourceSyncCursorState::Paused])
            ->exists();
    }

    private function isDue(DataSource $source, int $readIntervalMinutes): bool
    {
        $lastAttempt = SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->whereIn('scope', [OdooProductReader::SCOPE_TEMPLATE, OdooProductReader::SCOPE_VARIANT])
            ->max('last_attempt_at');

        if ($lastAttempt === null) {
            return true;
        }

        return CarbonImmutable::parse($lastAttempt)->addMinutes($readIntervalMinutes)->lte(CarbonImmutable::now());
    }
}
