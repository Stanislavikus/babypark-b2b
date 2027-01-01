<?php

namespace App\Jobs\Catalog;

use App\Services\ProductStructure\ProductTypeByCategory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** The dictionary or a brand says something else about categories now: types that follow a category are checked again. */
final class AssignProductTypesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(private readonly string $workspaceId)
    {
        // Reads every card of the shop once.
        $this->onConnection('database_connectors')->onQueue('connectors')->afterCommit();
    }

    public function handle(ProductTypeByCategory $types): void
    {
        $types->assign($this->workspaceId);
    }
}
