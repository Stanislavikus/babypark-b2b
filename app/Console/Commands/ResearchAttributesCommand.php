<?php

namespace App\Console\Commands;

use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Workspace;
use App\Services\Ai\AiModelChoice;
use App\Services\Ai\Attributes\AttributeFields;
use App\Services\Ai\Attributes\AttributeResearch;
use App\Services\Ai\Attributes\AttributeSubject;
use App\Services\Ai\Attributes\CharacteristicRegister;
use App\Services\Ai\Attributes\ResearchMemory;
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
        {--model= : Model that sorts and reads the pages; without it the usual model of the shop}
        {--judge= : Second model, best of another provider; without it the first one decides too}
        {--json= : Also save the full result to this file}
        {--save : Keep the results with their sources for the page of characteristics; cards of products do not change}
        {--pay : Send the paid requests; without it only the highest cost is shown}';

    protected $description = 'Search the internet for the characteristics of products and show every value with its sources and how well it is proven. Changes no card of a product.';

    public function handle(AttributeResearch $research, AttributeFields $fields, WorkspaceContext $context, CharacteristicRegister $register): int
    {
        $workspace = $context->current();
        $model = $this->option('model') === null ? AiModelChoice::for($workspace) : self::model($workspace, $this->option('model'));
        $judge = $this->option('judge') === null ? $model : self::model($workspace, $this->option('judge'));
        if ($model === null || $judge === null) {
            $this->error('No such model is switched on for this shop.');

            return self::FAILURE;
        }
        if (ResearchMemory::searchConnection($workspace) === null) {
            $this->error('No search service is connected for this shop.');

            return self::FAILURE;
        }

        $subjects = [];
        if ($this->argument('ids') !== []) {
            $register->applyRules($workspace, array_map(intval(...), $this->argument('ids')));
        }
        foreach (Product::query()->whereKey(array_map(intval(...), $this->argument('ids')))->with(['brand', 'category', 'productType'])->get() as $product) {
            $subjects[] = [
                AttributeSubject::ofProduct($product),
                $register->toSearch($workspace, $product),
            ];
        }
        if ($this->option('name') !== null) {
            $subjects[] = [
                new AttributeSubject($this->option('name'), $this->option('brand'), $this->option('barcode'), $this->option('code')),
                ($type = ProductType::query()->where('code', $this->option('type'))->first()) === null ? [] : $fields->of($type),
            ];
        }

        $total = '0';
        $saved = [];

        foreach ($subjects as [$subject, $list]) {
            $this->line($subject->name);
            if ($list === []) {
                $this->warn('  no product type with characteristics: nothing to look for');

                continue;
            }

            if (! $this->option('pay')) {
                $total = bcadd($total, AttributeResearch::highestCost($model, $judge, count($list)), 6);
                $this->line(sprintf('  %d characteristics', count($list)));

                continue;
            }

            $report = $research->run($workspace, $subject, $list, $model, $judge);
            $total = bcadd($total, $report->costUsd, 6);
            $saved[] = $report->toArray();
            if ($this->option('save') && $subject->productId !== null) {
                $register->save($workspace, $subject->productId, $report);
            }

            foreach ($report->rounds as $round) {
                $this->line(sprintf('  round %d: %d searches, %d pages opened, %d of %d characteristics stated', $round['round'], $round['searches'], $round['pages_opened'], $round['answered'], count($report->findings)));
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
                $sites = array_column($finding->candidates, 'sites', 'value')[$finding->chosen] ?? [];
                $others = array_filter($finding->candidates, static fn (array $candidate): bool => (string) $candidate['value'] !== $finding->chosen && $candidate['sites'] !== []);
                $this->line(sprintf('  %-12s %s%s%s', $finding->level->value, $finding->field,
                    $finding->chosen === null ? '' : ' = '.$finding->shown().' ('.implode(', ', $sites).')',
                    $others === [] ? '' : ', also stated: '.implode(' | ', array_map(static fn (array $candidate): string => $candidate['shown'].' ('.implode(', ', $candidate['sites']).')', $others)),
                ));
            }
        }

        if ($this->option('json') !== null && $saved !== []) {
            file_put_contents($this->option('json'), json_encode($saved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        }
        $this->info(sprintf($this->option('pay') ? 'Cost: $%s' : 'Highest cost: $%s', $total));

        return self::SUCCESS;
    }

    private static function model(Workspace $workspace, string $id): ?AiModel
    {
        return AiModel::query()
            ->whereIn('ai_connection_id', AiConnection::usableBy((string) $workspace->id)->select('id'))
            ->where('model_id', $id)->first();
    }
}
