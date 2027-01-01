<?php

namespace App\Jobs\ProductImport;

use App\Models\User;
use App\Models\Workspace;
use App\Services\ProductImport\ProductImportApplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ApplyProductImportJob implements ShouldQueue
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
        private readonly string $sessionId,
    ) {}

    public function handle(ProductImportApplier $applier): void
    {
        $workspace = Workspace::query()->whereKey($this->workspaceId)->firstOrFail();
        $user = User::query()->whereKey($this->userId)->firstOrFail();

        $applier->runApply($user, $workspace, $this->sessionId);
    }
}
