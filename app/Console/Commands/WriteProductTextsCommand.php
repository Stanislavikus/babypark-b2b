<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\User;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiCost;
use App\Services\Ai\Texts\ProductTextWriter;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

final class WriteProductTextsCommand extends Command
{
    protected $signature = 'products:write-texts
        {ids* : Products}
        {--pay : Send the paid requests; without it only what is missing and the highest cost are shown}
        {--apply= : Write the texts into empty fields, as this user id; needs --pay}';

    protected $description = 'Write the missing descriptions, meta titles and meta descriptions of products from their characteristics.';

    public function handle(ProductTextWriter $writer, WorkspaceContext $context): int
    {
        $workspace = $context->current();
        $actor = $this->option('apply') === null ? null : User::query()->findOrFail($this->option('apply'));
        if ($actor !== null && ! $this->option('pay')) {
            $this->error('There is nothing to write without --pay.');

            return self::FAILURE;
        }
        $total = 0.0;

        foreach (Product::query()->whereKey(array_map(intval(...), $this->argument('ids')))->with('category')->get() as $product) {
            $this->line("#{$product->id} {$product->name}");

            try {
                $call = $writer->call($workspace, $product);
                if ($call === null) {
                    $this->line('  nothing is missing');

                    continue;
                }
                foreach ($writer->missing($workspace, $product) as $field => $languages) {
                    $this->line("  missing {$field}: ".implode(', ', $languages));
                }
                if (! $this->option('pay')) {
                    $total += (float) AiCost::of($call->model, $call->estimatedInputTokens(), $call->maxOutputTokens);

                    continue;
                }

                $draft = $writer->draft($workspace, $product);
            } catch (AiCallFailed $failure) {
                $this->error('  '.$failure->reason->value);

                return self::FAILURE;
            }

            $total += (float) $draft->costUsd;
            foreach ($draft->texts as $field => $texts) {
                foreach ($texts as $locale => $text) {
                    $this->line("  {$field} {$locale}: {$text}");
                }
            }
            foreach ($draft->rejected as $item) {
                $this->warn("  left out {$item['field']} {$item['locale']}: {$item['reason']}");
            }
            foreach ($draft->doubts as $field => $reasons) {
                foreach ($reasons as $locale => $reason) {
                    $this->warn("  not written, look at it: {$field} {$locale}: {$reason}");
                }
            }
            if ($actor !== null) {
                $this->info('  written: '.$writer->apply($workspace, $draft, $actor));
            }
        }

        $this->info(sprintf($this->option('pay') ? 'Cost: $%.4f' : 'Highest cost: $%.4f', $total));

        return self::SUCCESS;
    }
}
