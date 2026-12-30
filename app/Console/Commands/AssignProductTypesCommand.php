<?php

namespace App\Console\Commands;

use App\Services\ProductStructure\ProductTypeByCategory;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

final class AssignProductTypesCommand extends Command
{
    protected $signature = 'products:assign-types {--apply : Write; without it only the numbers are shown}
        {--differing : Show products whose type, set before or by a person, is not the one of their category}
        {--follow= : Ids of products from that list, separated by commas, that follow their category from now on; written with --apply}';

    protected $description = 'Give products of the current company the type their category leads to. A type chosen by a person is never changed.';

    public function handle(ProductTypeByCategory $types, WorkspaceContext $context): int
    {
        $workspaceId = (string) $context->id();
        if ($this->option('differing')) {
            $rows = $types->differing($workspaceId);
            $this->table(['id', 'sku', 'name', 'category', 'type now', 'type of the category'], $rows);
            $this->line('differing '.count($rows));

            return self::SUCCESS;
        }

        if (filled($this->option('follow'))) {
            $ids = array_values(array_unique(array_map(intval(...), explode(',', (string) $this->option('follow')))));
            $this->line($this->option('apply') ? 'following '.$types->letFollow($workspaceId, $ids) : 'would follow '.count($ids));

            return self::SUCCESS;
        }

        foreach ($types->assign($workspaceId, write: (bool) $this->option('apply')) as $name => $number) {
            $this->line(sprintf('%-17s %d', $name, $number));
        }

        return self::SUCCESS;
    }
}
