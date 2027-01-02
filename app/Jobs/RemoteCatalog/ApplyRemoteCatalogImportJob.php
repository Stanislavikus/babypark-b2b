<?php

namespace App\Jobs\RemoteCatalog;

use App\Models\ConnectorAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ApplyRemoteCatalogImportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        private readonly string $workspaceId,
        private readonly string $userId,
        private readonly string $connectorAccountId,
    ) {}

    public function handle(RemoteCatalogImportRunService $runService, ProductPreparationService $preparation): void
    {
        $workspace = Workspace::query()->whereKey($this->workspaceId)->firstOrFail();
        $user = User::query()->whereKey($this->userId)->firstOrFail();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($this->connectorAccountId)
            ->firstOrFail();

        $preparation->prepareImported($workspace, $runService->run($user, $workspace, $account));
    }
}
