<?php

namespace Tests\Feature\Sources\Records;

use App\Enums\DataSourceType;
use App\Enums\SourceSyncCursorState;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Records\SourceCursorStore;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class SourceCursorStoreTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private SourceCursorStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->store = app(SourceCursorStore::class);
    }

    #[Test]
    public function second_acquire_while_lock_active_returns_null(): void
    {
        $source = $this->source();

        $first = $this->store->acquire($source, 'product.template', 120);
        $second = $this->store->acquire($source, 'product.template', 120);

        $this->assertNotNull($first);
        $this->assertNull($second);
    }

    #[Test]
    public function advance_with_wrong_token_is_rejected(): void
    {
        $source = $this->source();
        $token = $this->store->acquire($source, 'product.template', 120);

        $this->assertFalse($this->store->advance($source, 'product.template', 'wrong-token', ['id' => 1]));

        $row = SourceSyncCursor::withoutWorkspaceScope()->where('scope', 'product.template')->firstOrFail();
        $this->assertSame(SourceSyncCursorState::Running, $row->state);
        $this->assertNull($row->cursor);
    }

    #[Test]
    public function fail_does_not_move_cursor(): void
    {
        $source = $this->source();

        SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'scope' => 'product.template',
            'cursor' => ['write_date' => '2026-12-17 08:00:00', 'id' => 10],
            'state' => SourceSyncCursorState::Idle,
        ]);

        $token = $this->store->acquire($source, 'product.template', 60);
        $this->store->fail($source, 'product.template', (string) $token, 'network', 'timeout');

        $row = SourceSyncCursor::withoutWorkspaceScope()->where('scope', 'product.template')->firstOrFail();

        $this->assertEquals(['id' => 10, 'write_date' => '2026-12-17 08:00:00'], $row->cursor);
        $this->assertSame(SourceSyncCursorState::Error, $row->state);
    }

    #[Test]
    public function auth_failed_blocks_acquire_until_resume(): void
    {
        $source = $this->source();
        $token = $this->store->acquire($source, 'product.product', 60);

        $this->store->fail($source, 'product.product', (string) $token, 'auth_failed', 'bad login');

        $this->assertNull($this->store->acquire($source, 'product.product', 60));

        $this->store->resume($source, 'product.product');

        $this->assertNotNull($this->store->acquire($source, 'product.product', 60));
    }

    #[Test]
    public function advance_with_stale_token_after_reacquire_does_not_touch_new_lease(): void
    {
        $source = $this->source();
        $scope = 'product.template.stale-advance';

        SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'scope' => $scope,
            'cursor' => ['write_date' => '2026-12-17 08:00:00', 'id' => 10],
            'state' => SourceSyncCursorState::Idle,
        ]);

        $tokenA = $this->store->acquire($source, $scope, 60);
        $this->assertNotNull($tokenA);

        SourceSyncCursor::withoutWorkspaceScope()
            ->where('scope', $scope)
            ->update(['locked_until' => now()->subSecond()]);

        $tokenB = $this->store->acquire($source, $scope, 60);
        $this->assertNotNull($tokenB);

        $this->assertFalse($this->store->advance($source, $scope, (string) $tokenA, ['id' => 99]));

        $row = SourceSyncCursor::withoutWorkspaceScope()->where('scope', $scope)->firstOrFail();
        $this->assertSame($tokenB, $row->lock_token);
        $this->assertSame(SourceSyncCursorState::Running, $row->state);
        $this->assertEquals(['id' => 10, 'write_date' => '2026-12-17 08:00:00'], $row->cursor);
    }

    #[Test]
    public function fail_with_stale_token_after_reacquire_does_not_touch_new_lease(): void
    {
        $source = $this->source();
        $scope = 'product.template.stale-fail';

        $tokenA = $this->store->acquire($source, $scope, 60);
        $this->assertNotNull($tokenA);

        SourceSyncCursor::withoutWorkspaceScope()
            ->where('scope', $scope)
            ->update(['locked_until' => now()->subSecond()]);

        $tokenB = $this->store->acquire($source, $scope, 60);
        $this->assertNotNull($tokenB);

        $this->assertFalse($this->store->fail($source, $scope, (string) $tokenA, 'network', 'timeout'));

        $row = SourceSyncCursor::withoutWorkspaceScope()->where('scope', $scope)->firstOrFail();
        $this->assertSame($tokenB, $row->lock_token);
        $this->assertSame(SourceSyncCursorState::Running, $row->state);
    }

    #[Test]
    public function expired_lock_allows_new_acquire(): void
    {
        Carbon::setTestNow('2026-12-18 10:00:00');
        $source = $this->source();

        $token = $this->store->acquire($source, 'product.category', 10);
        $this->assertNotNull($token);

        Carbon::setTestNow('2026-12-18 10:00:30');

        $next = $this->store->acquire($source, 'product.category', 10);
        $this->assertNotNull($next);
        $this->assertNotSame($token, $next);
    }

    private function source(): DataSource
    {
        $workspace = $this->defaultWorkspace();

        return DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-cursor',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
        ]);
    }
}
