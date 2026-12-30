<?php

namespace App\Console\Commands;

use App\Services\ProductStructure\ProductTypeByCategory;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

final class AssignProductTypesCommand extends Command
{
    protected $signature = 'products:assign-types {--apply : Write; without it only the numbers are shown}';

    protected $description = 'Give products of the current company the type their category leads to. A type chosen by a person is never changed.';

    public function handle(ProductTypeByCategory $types, WorkspaceContext $context): int
    {
        foreach ($types->assign((string) $context->id(), write: (bool) $this->option('apply')) as $name => $number) {
            $this->line(sprintf('%-17s %d', $name, $number));
        }

        return self::SUCCESS;
    }
}
