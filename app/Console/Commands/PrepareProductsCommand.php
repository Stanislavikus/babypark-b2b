<?php

namespace App\Console\Commands;

use App\Enums\AiProcessVersionStatus;
use App\Models\Category;
use App\Models\ProductPreparation;
use App\Models\User;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

final class PrepareProductsCommand extends Command
{
    protected $signature = 'products:prepare
        {ids* : Products}
        {--draft : Use the draft of the names dictionary; only to look}
        {--apply= : Write, as this user id}
        {--undo= : Take back what was filled, as this user id}';

    protected $description = 'Show or fill the category, brand, name and characteristics of drafts from a source by the names dictionary.';

    public function handle(ProductPreparationService $service, WorkspaceContext $context): int
    {
        $workspace = $context->current();
        $ids = array_map(intval(...), $this->argument('ids'));

        if ($this->option('undo') !== null) {
            $actor = User::query()->findOrFail($this->option('undo'));
            $undone = ProductPreparation::query()->whereIn('product_id', $ids)->whereNull('undone_at')->get()
                ->filter(fn (ProductPreparation $preparation): bool => $service->undo($workspace, $preparation, $actor));
            $this->info('Undone: '.$undone->count());

            return self::SUCCESS;
        }

        if ($this->option('draft') && $this->option('apply') !== null) {
            $this->error('A draft of the dictionary is only for looking.');

            return self::FAILURE;
        }

        $versions = ProcessVersions::of(NameSettings::class);
        $version = $this->option('draft') ? $versions->find($workspace, AiProcessVersionStatus::Draft) : null;
        $plans = $service->plan($workspace, $ids, NameSettings::normalize($versions->settings($workspace, $version)));
        $categories = Category::query()->pluck('name', 'id');

        $this->table(['ID', 'Original', 'Type', 'Category', 'Brand', 'Name', 'Fields'], array_map(static fn ($plan): array => [
            $plan->productId, $plan->original, $plan->type ?? '-', $categories[$plan->categoryId] ?? '-', $plan->brandId === null ? '-' : '+', array_values($plan->names)[0] ?? '-',
            implode(', ', array_map(static fn (string $key, array $field): string => substr($key, 6).'='.json_encode($field['value'], JSON_UNESCAPED_UNICODE), array_keys($plan->fields), $plan->fields)) ?: '-',
        ], $plans));

        if ($this->option('apply') !== null) {
            $this->info('Changed: '.count($service->apply($workspace, $plans, User::query()->findOrFail($this->option('apply')))));
        }

        return self::SUCCESS;
    }
}
