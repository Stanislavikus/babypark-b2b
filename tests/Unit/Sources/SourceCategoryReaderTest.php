<?php

namespace Tests\Unit\Sources;

use App\Enums\DataSourceType;
use App\Models\Category;
use App\Models\DataSource;
use App\Models\SourceCategory;
use App\Models\Workspace;
use App\Services\Sources\Categories\PlatformSourceCategoryReader;
use App\Services\Sources\Categories\SourceCategoryReaderFactory;
use App\Services\Sources\Categories\StoredSourceCategoryReader;
use App\Services\Sources\DataSourceRegistry;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class SourceCategoryReaderTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function platform_reader_lists_workspace_category_tree_without_writing_source_categories(): void
    {
        $workspace = $this->defaultWorkspace();

        $root = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Корінь',
            'sort_order' => 1,
        ]);
        $child = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Дитина',
            'parent_id' => $root->id,
            'sort_order' => 2,
            'localized_names' => ['ru' => 'Ребёнок'],
        ]);

        $otherWorkspace = Workspace::query()->create(['name' => 'Foreign', 'is_default' => false]);
        Category::withoutWorkspaceScope()->create([
            'workspace_id' => $otherWorkspace->id,
            'name' => 'Чужа',
        ]);

        $platform = app(DataSourceRegistry::class)->platform($workspace);
        $nodes = app(PlatformSourceCategoryReader::class)->listFor($platform);

        $this->assertDatabaseCount('source_categories', 0);
        $this->assertCount(2, $nodes);

        $byRef = collect($nodes)->keyBy(fn ($node) => $node->ref);

        $this->assertSame((string) $root->id, $byRef[(string) $root->id]->ref);
        $this->assertNull($byRef[(string) $root->id]->parentRef);
        $this->assertSame((string) $child->id, $byRef[(string) $child->id]->ref);
        $this->assertSame((string) $root->id, $byRef[(string) $child->id]->parentRef);
        $this->assertFalse($byRef[(string) $child->id]->isMissing);
        $this->assertSame(['ru' => 'Ребёнок'], $byRef[(string) $child->id]->localizedNames);
    }

    #[Test]
    public function stored_reader_marks_missing_since_as_is_missing(): void
    {
        $workspace = $this->defaultWorkspace();
        $source = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-test',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
        ]);

        SourceCategory::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_id' => '10',
            'name' => 'Active',
        ]);
        SourceCategory::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_id' => '11',
            'name' => 'Gone',
            'missing_since' => now(),
        ]);

        $nodes = app(StoredSourceCategoryReader::class)->listFor($source);
        $byRef = collect($nodes)->keyBy(fn ($node) => $node->ref);

        $this->assertFalse($byRef['10']->isMissing);
        $this->assertTrue($byRef['11']->isMissing);
    }

    #[Test]
    public function factory_selects_reader_by_data_source_type(): void
    {
        $workspace = $this->defaultWorkspace();
        $platform = app(DataSourceRegistry::class)->platform($workspace);
        $stored = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'onec-test',
            'type' => DataSourceType::Onec,
            'name' => '1C',
        ]);

        $factory = app(SourceCategoryReaderFactory::class);

        $this->assertInstanceOf(PlatformSourceCategoryReader::class, $factory->for($platform));
        $this->assertInstanceOf(StoredSourceCategoryReader::class, $factory->for($stored));
    }
}
