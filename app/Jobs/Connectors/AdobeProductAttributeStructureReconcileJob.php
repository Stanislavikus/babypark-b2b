<?php

namespace App\Jobs\Connectors;

use App\Models\ConnectorAccount;
use App\Services\Connectors\AdobeProductAttributeStructureReconciler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

class AdobeProductAttributeStructureReconcileJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public int $uniqueFor = 3600;

    public function __construct(
        private readonly string $workspaceId,
        private readonly string $connectorAccountId,
    ) {
        $this->onConnection('database_connectors');
        $this->onQueue('connectors');
    }

    public function uniqueId(): string
    {
        return "adobe-product-attribute-structure:{$this->workspaceId}:{$this->connectorAccountId}";
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->overlapKey()))
                ->releaseAfter(30)
                ->expireAfter(1100),
        ];
    }

    public function handle(AdobeProductAttributeStructureReconciler $reconciler): void
    {
        ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $this->workspaceId)
            ->whereKey($this->connectorAccountId)
            ->firstOrFail();

        try {
            $reconciler->reconcile($this->workspaceId, $this->connectorAccountId);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function workspaceId(): string
    {
        return $this->workspaceId;
    }

    public function connectorAccountId(): string
    {
        return $this->connectorAccountId;
    }

    private function overlapKey(): string
    {
        return "adobe-product-attribute-structure:{$this->workspaceId}:{$this->connectorAccountId}";
    }
}
