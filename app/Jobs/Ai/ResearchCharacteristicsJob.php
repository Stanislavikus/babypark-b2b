<?php

namespace App\Jobs\Ai;

use App\Models\Workspace;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\AiModelChoice;
use App\Services\Ai\Attributes\AttributeResearch;
use App\Services\Ai\Attributes\AttributeSubject;
use App\Services\Ai\Attributes\CharacteristicRegister;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Searches the characteristics of one product after another. Ends when a search could cost more than the agreed sum has left. */
final class ResearchCharacteristicsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** A paid request is never repeated by the queue itself. */
    public int $tries = 1;

    /**
     * @param  list<int>  $productIds
     * @param  string  $ceilingUsd  what all searches of the shop together may have cost at the end: spent before plus the agreed sum
     */
    public function __construct(public readonly string $workspaceId, public readonly array $productIds, public readonly string $ceilingUsd)
    {
        $this->onConnection('database_connectors')->onQueue('connectors');
    }

    public function handle(AttributeResearch $research, CharacteristicRegister $register, AiBudgetGuard $budget, WorkspaceContext $context): void
    {
        $workspace = Workspace::query()->find($this->workspaceId);
        $ids = $this->productIds;
        $id = array_shift($ids);
        // Settings and fields are read for the current company only.
        if ($workspace === null || $id === null || $context->id() !== $this->workspaceId) {
            return;
        }
        $models = AiModelChoice::independent($workspace, 2);
        $reader = $models[0] ?? null;
        $judge = $models[1] ?? $reader;
        if ($reader === null) {
            return;
        }
        $register->applyRules($workspace, [$id]);
        $product = $register->products($workspace)->with(['brand', 'category', 'productType'])->find($id);
        $fields = $product === null ? [] : $register->toSearch($workspace, $product);
        if ($fields !== []) {
            $highest = bcadd($budget->spentOnTask($this->workspaceId, AttributeResearch::TASK), AttributeResearch::highestCost($reader, $judge, count($fields)), 6);
            if (bccomp($highest, $this->ceilingUsd, 6) > 0) {
                return;
            }
            $report = $research->run($workspace, AttributeSubject::ofProduct($product), $fields, $reader, $judge);
            $register->save($workspace, $id, $report);
            // The service refused: the next product would be refused too.
            if ($report->stopped !== null) {
                return;
            }
        }
        if ($ids !== []) {
            // To the end of the queue: work of other people goes first.
            self::dispatch($this->workspaceId, $ids, $this->ceilingUsd);
        }
    }
}
