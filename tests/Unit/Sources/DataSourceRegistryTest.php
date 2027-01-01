<?php

namespace Tests\Unit\Sources;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\Workspace;
use App\Services\Sources\DataSourceRegistry;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class DataSourceRegistryTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private DataSourceRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->registry = app(DataSourceRegistry::class);
    }

    #[Test]
    public function platform_creates_system_source_idempotently(): void
    {
        $workspace = $this->defaultWorkspace();

        $first = $this->registry->platform($workspace);
        $second = $this->registry->platform($workspace);

        $this->assertTrue($first->is($second));
        $this->assertSame('platform', $first->code);
        $this->assertSame(DataSourceType::Platform, $first->type);
        $this->assertSame('Платформа', $first->name);
        $this->assertSame(
            1,
            DataSource::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('code', 'platform')
                ->count(),
        );
    }

    #[Test]
    public function for_workspace_orders_platform_first_then_sort_order_and_name(): void
    {
        $workspace = $this->defaultWorkspace();
        $this->registry->platform($workspace);

        DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'supplier-z',
            'type' => DataSourceType::Odoo,
            'name' => 'Zulu',
            'sort_order' => 5,
        ]);
        DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'supplier-a',
            'type' => DataSourceType::File,
            'name' => 'Alpha',
            'sort_order' => 1,
        ]);
        DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'supplier-b',
            'type' => DataSourceType::Onec,
            'name' => 'Beta',
            'sort_order' => 1,
        ]);

        $codes = $this->registry->forWorkspace($workspace)->pluck('code')->all();

        $this->assertSame(['platform', 'supplier-a', 'supplier-b', 'supplier-z'], $codes);
    }

    #[Test]
    public function find_respects_workspace_isolation(): void
    {
        $workspaceA = $this->defaultWorkspace();
        $workspaceB = Workspace::query()->create(['name' => 'Other', 'is_default' => false]);

        $sourceA = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceA->id,
            'code' => 'ext-a',
            'type' => DataSourceType::Odoo,
            'name' => 'A',
        ]);

        $this->assertTrue($this->registry->find($workspaceA, $sourceA->id)?->is($sourceA));
        $this->assertNull($this->registry->find($workspaceB, $sourceA->id));
    }

    #[Test]
    public function data_source_code_validation_rejects_invalid_pattern(): void
    {
        $workspace = $this->defaultWorkspace();

        $this->expectException(ValidationException::class);

        DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'BAD CODE',
            'type' => DataSourceType::Odoo,
            'name' => 'Invalid',
        ]);
    }

    #[Test]
    public function platform_sources_are_isolated_per_workspace(): void
    {
        $workspaceA = $this->defaultWorkspace();
        $workspaceB = Workspace::query()->create(['name' => 'Other', 'is_default' => false]);

        $platformA = $this->registry->platform($workspaceA);
        $platformB = $this->registry->platform($workspaceB);

        $this->assertNotSame($platformA->id, $platformB->id);
        $this->assertSame($workspaceA->id, $platformA->workspace_id);
        $this->assertSame($workspaceB->id, $platformB->workspace_id);
    }
}
