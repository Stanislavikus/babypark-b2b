<?php

namespace App\Jobs\Ai;

use App\Enums\AiFailure;
use App\Models\ProductTextRun;
use App\Services\Ai\Texts\TextWork;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Writes the ordered texts product by product. After each one the queue is free for checks and transfers of others. */
final class WriteProductTextsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** A paid request is never repeated by the queue itself. */
    public int $tries = 1;

    public function __construct(private readonly string $runId)
    {
        // The queue with a long time limit: a model may think for two minutes.
        $this->onConnection('database_connectors')->onQueue('connectors');
    }

    public function handle(TextWork $work): void
    {
        $run = ProductTextRun::withoutWorkspaceScope()->find($this->runId);

        if ($run !== null && $work->step($run)) {
            self::dispatch($this->runId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        ProductTextRun::withoutWorkspaceScope()->whereKey($this->runId)->whereNull('finished_at')
            ->update(['finished_at' => now(), 'failure' => AiFailure::Network]);
    }
}
