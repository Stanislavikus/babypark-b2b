<?php

namespace App\Console\Commands;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Jobs\Connectors\AdobeMagentoStructureRefreshJob;
use App\Models\ConnectorAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

final class AdobeMagentoStructureRefreshCoordinator extends Command
{
    protected $signature = 'connectors:dispatch-adobe-magento-structure-refresh';

    protected $description = 'Dispatch Magento structure refresh jobs for connected Adobe Commerce accounts.';

    public function handle(): int
    {
        try {
            $accounts = ConnectorAccount::withoutWorkspaceScope()
                ->where('is_enabled', true)
                ->where('connection_status', ConnectorAccountConnectionStatus::Connected->value)
                ->whereHas('connectorDefinition', static fn ($query) => $query->where('code', 'adobe_commerce'))
                ->get(['id', 'workspace_id']);

            foreach ($accounts as $account) {
                try {
                    AdobeMagentoStructureRefreshJob::dispatch(
                        (string) $account->workspace_id,
                        (string) $account->id,
                        (string) Str::uuid(),
                    );
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return self::SUCCESS;
    }
}
