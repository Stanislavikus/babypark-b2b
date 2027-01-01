<?php

namespace App\Jobs\Ai;

use App\Enums\AiFailure;
use App\Enums\BuyerVoiceStep;
use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\BuyerVoiceWork;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Goes on with reviews of products until they are ready. The search service prepares an answer for minutes, sometimes longer. */
final class PrepareBuyerVoiceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** About three hours of waiting for the search service, with the growing pauses below. */
    private const MAX_RUNS = 40;

    /** A paid request is never repeated by the queue itself. */
    public int $tries = 1;

    /** Has a default, so a job put into the queue by the previous version of the code still runs. */
    private string $step = BuyerVoiceStep::All->value;

    /** @var array{keys: array<int, string>, analyses: list<string>, answers: list<int>}|null */
    private ?array $agreed = null;

    /**
     * @param  list<int>  $productIds
     * @param  array{keys: array<int, string>, analyses: list<string>, answers: list<int>}|null  $agreed  what the person has agreed to pay for
     */
    public function __construct(private readonly string $workspaceId, private readonly array $productIds, private readonly int $run = 1, BuyerVoiceStep $step = BuyerVoiceStep::All, ?array $agreed = null)
    {
        $this->step = $step->value;
        $this->agreed = $agreed;
        // The queue with a long time limit: a model may think for two minutes.
        $this->onConnection('database_connectors')->onQueue('connectors');
    }

    public function handle(BuyerVoiceWork $work): void
    {
        $workspace = Workspace::query()->find($this->workspaceId);
        $step = BuyerVoiceStep::from($this->step);
        ['waiting' => $waiting, 'has_more' => $hasMore] = $workspace === null ? ['waiting' => [], 'has_more' => false] : $work->advance($workspace, $this->productIds, $step, $this->agreed);

        if ($hasMore) {
            // To the end of the queue: work of other people that came in the meantime goes first.
            self::dispatch($this->workspaceId, $waiting, $this->run, $step, $this->agreed);
        } elseif ($waiting !== [] && $this->run >= self::MAX_RUNS) {
            $work->giveUp($workspace, $waiting, AiFailure::Overloaded);
        } elseif ($waiting !== []) {
            self::dispatch($this->workspaceId, $waiting, $this->run + 1, $step, $this->agreed)->delay(min(300, 20 * $this->run));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $workspace = Workspace::query()->find($this->workspaceId);
        if ($workspace !== null) {
            app(BuyerVoiceWork::class)->giveUp($workspace, $this->productIds, AiFailure::Network);
        }
    }
}
