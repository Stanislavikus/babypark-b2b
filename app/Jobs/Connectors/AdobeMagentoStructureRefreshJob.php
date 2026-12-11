<?php

namespace App\Jobs\Connectors;

use App\Models\ConnectorAccount;
use App\Services\Sync\AdobeMagentoStructureRefreshService;
use App\Support\Connectors\ConnectorAccountOperationLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class AdobeMagentoStructureRefreshJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public int $tries = 3;

    public int $maxExceptions = 1;

    public int $uniqueFor = 3600;

    public function __construct(
        private readonly string $workspaceId,
        private readonly string $connectorAccountId,
        private readonly string $executionToken,
    ) {
        $this->onConnection('database_connectors');
        $this->onQueue('connectors');
    }

    public function uniqueId(): string
    {
        return "adobe-magento-structure:{$this->workspaceId}:{$this->connectorAccountId}";
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("adobe-magento-structure:{$this->connectorAccountId}"))
                ->shared()
                ->releaseAfter(120)
                ->expireAfter(1100),
        ];
    }

    public function handle(AdobeMagentoStructureRefreshService $service): void
    {
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $this->workspaceId)
            ->whereKey($this->connectorAccountId)
            ->firstOrFail();

        $service->refresh($account);
    }
}