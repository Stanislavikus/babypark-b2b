<?php

namespace App\Jobs\Ai;

use App\Enums\AiFailure;
use App\Models\Workspace;
use App\Services\Catalog\Brands\BrandLookupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Looks up one brand, so that work of other people can go between two of them. */
final class LookUpBrandJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** A paid request is never repeated by the queue itself. */
    public int $tries = 1;

    public function __construct(private readonly string $workspaceId, private readonly string $brandId)
    {
        // The queue with a long time limit: a model may think for two minutes.
        $this->onConnection('database_connectors')->onQueue('connectors');
    }

    public function handle(BrandLookupService $lookup): void
    {
        $workspace = Workspace::query()->find($this->workspaceId);
        if ($workspace !== null) {
            $lookup->run($workspace, $this->brandId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $workspace = Workspace::query()->find($this->workspaceId);
        if ($workspace !== null) {
            app(BrandLookupService::class)->giveUp($workspace, $this->brandId, AiFailure::Network);
        }
    }
}
