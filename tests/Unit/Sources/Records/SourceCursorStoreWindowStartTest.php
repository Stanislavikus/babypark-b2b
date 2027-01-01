<?php

namespace Tests\Unit\Sources\Records;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\Workspace;
use App\Services\Sources\Records\SourceCursorStore;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SourceCursorStoreWindowStartTest extends TestCase
{
    use RefreshDatabase;

    private SourceCursorStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->store = new SourceCursorStore;
    }

    #[Test]
    public function window_start_applies_overlap_seconds(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');

        $start = $this->store->windowStart([
            'write_date' => '2026-12-18 12:10:00',
            'id' => 42,
        ], 600);

        $this->assertNotNull($start);
        $this->assertSame('2026-12-18 12:00:00', $start->toDateTimeString());
    }

    #[Test]
    public function overlap_seconds_default_comes_from_data_source_settings(): void
    {
        $workspace = Workspace::query()->where('is_default', true)->sole();

        $source = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-overlap',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
            'settings' => ['cursor_overlap_seconds' => 120],
        ]);

        $this->assertSame(120, $this->store->overlapSecondsFor($source));
        $this->assertSame(600, $this->store->overlapSecondsFor(
            DataSource::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'code' => 'odoo-default',
                'type' => DataSourceType::Odoo,
                'name' => 'Odoo 2',
            ])
        ));
    }
}
