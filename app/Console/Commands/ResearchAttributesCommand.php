<?php

namespace App\Console\Commands;

use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\Product;
use App\Models\ProductType;
use App\Services\Ai\AiCost;
use App\Services\Ai\AiModelChoice;
use App\Services\Ai\Attributes\AttributeFields;
use App\Services\Ai\Attributes\AttributeFinding;
use App\Services\Ai\Attributes\AttributeResearch;
use App\Services\Ai\Attributes\AttributeSubject;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

final class ResearchAttributesCommand extends Command
{
    protected $signature = 'products:research-attributes
        {ids?* : Products of the catalogue}
        {--name= : A product that is not in the catalogue: its name as the supplier gives it}
        {--brand= : Its brand}
        {--barcode= : Its barcode}
        {--code= : Its code of the supplier or the manufacturer}
        {--type= : Code of its product type; the characteristics are taken from that type}
        {--model= : Model to use; without it the usual model of the shop}
        {--rounds=2 : How many times what is not confirmed is searched again}
        {--searches=6 : Searches the model may make in one round}
        {--fetches=8 : Pages the model may read in one round}
        {--json= : Also save the full result to this file}
        {--pay : Send the paid requests; without it only the highest cost is shown}';

    protected $description = 'Let a model search the internet for the characteristics of products and show what at least two sites confirm. Writes nothing into products.';

    public function handle(AttributeResearch $research, AttributeFields $fields, WorkspaceContext $context): int
    {
        $workspace = $context->current();
        $model = $this->option('model') === null
            ? AiModelChoice::for($workspace)
            : AiModel::query()
                ->whereIn('ai_connection_id', AiConnection::usableBy((string) $workspace->id)->select('id'))
                ->where('model_id', $this->option('model'))->first();
        if ($model === null) {
            $this->error('No such model is switched on for this shop.');

            return self::FAILURE;
        }

        $subjects = [];
        foreach (Product::query()->whereKey(array_map(intval(...), $this->argument('ids')))->with(['brand', 'category', 'productType'])->get() as $product) {
            $subjects[] = [
                new AttributeSubject($product->name, $product->brand?->name, $product->barcode_ean, null, $product->category?->name, (int) $product->id, $product->brand?->id),
                $product->productType,
            ];
        }
        if ($this->option('name') !== null) {
            $subjects[] = [
                new AttributeSubject($this->option('name'), $this->option('brand'), $this->option('barcode'), $this->option('code')),
                ProductType::query()->where('code', $this->option('type'))->first(),
            ];
        }

        [$rounds, $searches, $fetches] = [(int) $this->option('rounds'), (int) $this->option('searches'), (int) $this->option('fetches')];
        $total = '0';
        $saved = [];

        foreach ($subjects as [$subject, $type]) {
            $this->line($subject->name);
            $list = $type === null ? [] : $fields->of($type);
            if ($list === []) {
                $this->warn('  no product type with characteristics: nothing to look for');

                continue;
            }

            if (! $this->option('pay')) {
                $call = $research->call($workspace, $subject, $list, $model, $searches, $fetches);
                $round = bcadd(
                    AiCost::of($model, $call->estimatedInputTokens() + $call->estimatedWebTokens(), $call->maxOutputTokens),
                    (string) AiCost::ofWebSearches((string) AiConnection::usableBy((string) $workspace->id)->find($model->ai_connection_id)?->driver, $searches),
                    6,
                );
                $total = bcadd($total, bcmul($round, (string) (1 + $rounds), 6), 6);
                $this->line(sprintf('  %d characteristics, up to %d rounds', count($list), 1 + $rounds));

                continue;
            }

            $report = $research->run($workspace, $subject, $list, $model, $rounds, $searches, $fetches);
            $total = bcadd($total, $report->costUsd, 6);
            $saved[] = $report->toArray();

            foreach ($report->rounds as $round) {
                $this->line(sprintf('  round %d: confirmed %d of %d, searches %d, pages read %d, $%s', $round['round'], $round['confirmed'], count($list), $round['searches'], $round['pages_read'], $round['cost_usd']));
            }
            $this->line('  confirmed under each rule: '.implode(', ', array_map(
                static fn (string $policy, int $confirmed): string => $policy.' '.$confirmed,
                array_keys($report->confirmedByPolicy()),
                $report->confirmedByPolicy(),
            )));
            if ($report->stopped !== null) {
                $this->warn('  stopped: '.$report->stopped);
            }
            foreach ($report->findings as $finding) {
                $best = $finding->candidates[0] ?? null;
                $this->line(sprintf('  %-10s %s%s', $finding->status, $finding->field, match ($finding->status) {
                    AttributeFinding::CONFIRMED, AttributeFinding::SINGLE => ' = '.$best['shown'].' ('.implode(', ', $best['sites']).')',
                    AttributeFinding::CONFLICT => ': '.implode(' | ', array_map(static fn (array $candidate): string => $candidate['shown'].' ('.implode(', ', $candidate['sites']).')', $finding->candidates)),
                    default => $finding->unusable === [] ? '' : ': stated but not usable: '.implode(' | ', array_unique(array_column($finding->unusable, 'value'))),
                }));
            }
        }

        if ($this->option('json') !== null && $saved !== []) {
            file_put_contents($this->option('json'), json_encode($saved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        }
        $this->info(sprintf($this->option('pay') ? 'Cost: $%s' : 'Highest cost: $%s', $total));

        return self::SUCCESS;
    }
}
