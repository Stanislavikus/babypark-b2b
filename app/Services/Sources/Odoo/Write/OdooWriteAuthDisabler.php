<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\DataSource;
use Illuminate\Support\Facades\DB;

final class OdooWriteAuthDisabler
{
    public function disableWrite(DataSource $dataSource, string $reason): void
    {
        DB::transaction(function () use ($dataSource, $reason): void {
            $locked = DataSource::withoutWorkspaceScope()
                ->whereKey($dataSource->id)
                ->lockForUpdate()
                ->firstOrFail();

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $settings['write_enabled'] = false;
            $settings['last_write_auth_failure_at'] = now()->toIso8601String();
            $settings['last_write_auth_failure_reason'] = $reason;
            $locked->settings = $settings;
            $locked->save();
        });
    }
}
