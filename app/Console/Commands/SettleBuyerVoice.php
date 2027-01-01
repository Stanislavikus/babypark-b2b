<?php

namespace App\Console\Commands;

use App\Services\Ai\BuyerVoice\SavedReviews;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

/** Paid reviews whose model is not proven: a list of them, and the word of a person about whose they are. Pays for nothing. */
final class SettleBuyerVoice extends Command
{
    protected $signature = 'buyer-voice:aside
        {--all : prove all saved reviews again by the rule in force, not only those set aside}
        {--key= : reviews to give to a product, as the list names them}
        {--product= : id of the product they are about}';

    protected $description = 'List reviews set aside and confirm whose they are';

    public function handle(SavedReviews $saved, WorkspaceContext $context): int
    {
        $workspace = $context->current();
        if ($this->option('key') !== null && ! $saved->confirm($workspace, (string) $this->option('key'), (int) $this->option('product'))) {
            $this->error('Nothing has changed: the product has another model, or it has reviews already.');

            return self::FAILURE;
        }
        $this->table(['Key', 'Bought as', 'Reviews', 'Cards', 'Owner'], array_map(static fn (array $row): array => [
            $row['key'], implode("\n", $row['titles']), $row['reviews'],
            implode("\n", array_map(static fn (int $id, string $name): string => $id.' '.$name, array_keys($row['cards']), $row['cards'])), $row['owner'] ?? 'not proven',
        ], $saved->settle($workspace, onlyAside: ! $this->option('all'))));

        return self::SUCCESS;
    }
}
