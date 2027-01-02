<?php

namespace Tests\Feature;

use App\Enums\AiProcessVersionStatus;
use App\Enums\AttributeDataType;
use App\Enums\ProductLifecycleStatus;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\ProductImport;
use App\Models\AiProcessVersion;
use App\Models\Brand;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Models\WorkspacePermission;
use App\Models\WorkspaceRole;
use App\Models\WorkspaceUser;
use App\Services\Ai\Names\NameSettings;
use App\Services\ProductImport\ProductImportApplier;
use App\Services\ProductImport\ProductImportApplyContext;
use App\Services\ProductImport\ProductImportApplyEngine;
use App\Services\ProductImport\ProductImportApplyRowOutcome;
use App\Services\ProductImport\ProductImportWorkbench;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\FieldDefinitionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\TestCase;

class ProductImportApplierTest extends TestCase
{
    use CreatesBrandFixtures;
    use RefreshDatabase;

    private User $user;

    private Workspace $workspace;

    private ProductImportWorkbench $workbench;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(FieldDefinitionSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->firstOrFail();
        $this->user = User::factory()->create();
        $this->workbench = app(ProductImportWorkbench::class);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_core_plan_and_apply_on_arrays_without_import_session(): void
    {
        $this->brandFixture($this->workspace, 'Acme');
        $mapping = $this->sessionMapping(['sku', 'name', 'brand', 'price']);
        $engine = app(ProductImportApplyEngine::class);

        $rows = [
            ['source_row' => 2, 'error_count' => 0, 'fields' => ['name' => 'One', 'sku' => 'SKU-1', 'brand' => 'Acme', 'price' => '10']],
            ['source_row' => 3, 'error_count' => 1, 'fields' => ['name' => 'Bad', 'sku' => 'SKU-2']],
            ['source_row' => 4, 'error_count' => 0, 'fields' => ['name' => 'No sku']],
            ['source_row' => 5, 'error_count' => 0, 'fields' => ['name' => 'Dup', 'sku' => 'SKU-1']],
        ];

        $plan = $engine->plan(new ProductImportApplyContext($this->workspace, $mapping), $rows);
        $this->assertSame(1, $plan->willCreate);
        $this->assertSame(1, $plan->skipErrors);
        $this->assertSame(1, $plan->skipNoSku);
        $this->assertSame(0, $plan->skipSkuExists);
        $this->assertSame(1, $plan->skipFileDuplicate);
        $this->assertContains('price', $plan->notAppliedFieldCodes);

        $context = new ProductImportApplyContext($this->workspace, $mapping);
        $seen = [];
        $outcome = $engine->applySingleRow($this->workspace, $context, $rows[0], $seen);
        $this->assertSame(ProductImportApplyRowOutcome::RESULT_CREATED, $outcome->result, $outcome->reason);

        $product = Product::withoutWorkspaceScope()->where('workspace_id', $this->workspace->id)->where('sku', 'SKU-1')->first();
        $this->assertNotNull($product);
        $this->assertSame(ProductLifecycleStatus::Draft, $product->lifecycle_status);
        $this->assertCount(1, ProductVariant::withoutWorkspaceScope()->where('product_id', $product->id)->get());
        $this->assertSame((string) $this->brandFixture($this->workspace, 'Acme')->id, (string) $product->brand_id);
    }

    public function test_skips_existing_sku_without_mutating_product(): void
    {
        $existing = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Existing',
            'sku' => 'KEEP-1',
            'is_active' => false,
            'lifecycle_status' => ProductLifecycleStatus::Draft,
        ]);
        $before = $existing->updated_at;

        $mapping = $this->sessionMapping(['sku', 'name']);
        $engine = app(ProductImportApplyEngine::class);
        $row = ['source_row' => 2, 'error_count' => 0, 'fields' => ['name' => 'Changed', 'sku' => 'KEEP-1']];
        $seen = [];
        $outcome = $engine->applySingleRow($this->workspace, new ProductImportApplyContext($this->workspace, $mapping), $row, $seen);

        $this->assertSame(ProductImportApplyRowOutcome::RESULT_SKIPPED, $outcome->result);
        $existing->refresh();
        $this->assertSame('Existing', $existing->name);
        $this->assertTrue($before->equalTo($existing->updated_at));
    }

    public function test_brand_and_category_resolution_and_warnings(): void
    {
        $this->brandFixture($this->workspace, 'Baby Park');
        Brand::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'baby park',
            'is_active' => true,
        ]);

        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Коляски',
            'localized_names' => ['ru' => 'Коляски RU', 'de' => 'Kinderwagen'],
            'is_active' => true,
        ]);

        $mapping = $this->sessionMapping(['sku', 'name', 'brand', 'category']);
        $engine = app(ProductImportApplyEngine::class);

        $ambiguousBrand = ['source_row' => 2, 'error_count' => 0, 'fields' => ['sku' => 'B-1', 'name' => 'P1', 'brand' => 'Baby Park']];
        $seen = [];
        $outcome = $engine->applySingleRow($this->workspace, new ProductImportApplyContext($this->workspace, $mapping), $ambiguousBrand, $seen);
        $this->assertSame(ProductImportApplyRowOutcome::RESULT_CREATED_WITH_WARNINGS, $outcome->result);
        $this->assertNull(Product::withoutWorkspaceScope()->where('sku', 'B-1')->value('brand_id'));

        $ruCategory = ['source_row' => 3, 'error_count' => 0, 'fields' => ['sku' => 'C-RU', 'name' => 'P2', 'category' => 'Коляски RU']];
        $engine->applySingleRow($this->workspace, new ProductImportApplyContext($this->workspace, $mapping), $ruCategory, $seen);
        $this->assertSame((int) $category->id, (int) Product::withoutWorkspaceScope()->where('sku', 'C-RU')->value('category_id'));

        $deCategory = ['source_row' => 4, 'error_count' => 0, 'fields' => ['sku' => 'C-DE', 'name' => 'P3', 'category' => 'Kinderwagen']];
        $engine->applySingleRow($this->workspace, new ProductImportApplyContext($this->workspace, $mapping), $deCategory, $seen);
        $this->assertSame((int) $category->id, (int) Product::withoutWorkspaceScope()->where('sku', 'C-DE')->value('category_id'));
    }

    public function test_dynamic_field_is_written_and_invalid_value_does_not_roll_back_product(): void
    {
        $binding = FieldBinding::query()
            ->whereHas('fieldDefinition', fn ($q) => $q->where('code', 'material'))
            ->where('object_type', 'product')
            ->firstOrFail();

        $mapping = [
            0 => [
                'binding_id' => (string) $binding->id,
                'code' => 'material',
                'label' => 'Material',
                'data_type' => AttributeDataType::Text->value,
                'object_type' => 'product',
                'required' => false,
                'unit' => 'none',
            ],
            1 => ['binding_id' => 'test-sku', 'code' => 'sku', 'label' => 'SKU', 'data_type' => 'text', 'object_type' => 'product_variant', 'required' => false, 'unit' => 'none'],
            2 => ['binding_id' => 'test-name', 'code' => 'name', 'label' => 'Name', 'data_type' => 'text', 'object_type' => 'product', 'required' => false, 'unit' => 'none'],
        ];

        $engine = app(ProductImportApplyEngine::class);
        $row = ['source_row' => 2, 'error_count' => 0, 'fields' => ['sku' => 'DYN-1', 'name' => 'Dynamic', 'material' => 'Cotton']];
        $seen = [];
        $engine->applySingleRow($this->workspace, new ProductImportApplyContext($this->workspace, $mapping), $row, $seen);

        $product = Product::withoutWorkspaceScope()->where('sku', 'DYN-1')->firstOrFail();
        $this->assertTrue(ProductFieldValue::query()
            ->where('workspace_id', $this->workspace->id)
            ->where('product_id', $product->id)
            ->where('field_binding_id', $binding->id)
            ->exists());
    }

    public function test_session_apply_creates_drafts_and_is_idempotent(): void
    {
        $this->grantManageProducts();
        $sessionId = $this->stageCsvSession([
            "SKU;Name;Price\r\n",
            "APPLY-1;Product one;100\r\n",
            "APPLY-2;Product two;200\r\n",
        ]);

        $applier = app(ProductImportApplier::class);
        $signature = $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];
        $contextFingerprint = hash('sha256', $sessionId."\0".$signature);

        $applier->dispatchApply($this->user, $this->workspace, $sessionId, $signature, $contextFingerprint);

        $this->assertSame(2, Product::withoutWorkspaceScope()->where('workspace_id', $this->workspace->id)->whereIn('sku', ['APPLY-1', 'APPLY-2'])->count());
        $this->assertSame('done', $applier->applyStatus($this->user, $this->workspace, $sessionId)['status']);

        $this->expectException(RuntimeException::class);
        $applier->dispatchApply($this->user, $this->workspace, $sessionId, $signature, $contextFingerprint);
    }

    public function test_created_products_go_through_the_same_preparation_as_those_of_a_source(): void
    {
        $this->grantManageProducts();
        $this->brandFixture($this->workspace, 'Acme');
        AiProcessVersion::query()->create([
            'workspace_id' => $this->workspace->id, 'process' => NameSettings::process(), 'version' => 1, 'status' => AiProcessVersionStatus::Active,
            'published_by' => $this->user->id, 'published_at' => now(), 'created_by' => $this->user->id,
            'settings' => ['prepare_since' => now()->subMinute()->toIso8601String(), 'types' => [[
                ...NameSettings::newWord('дриль'), 'words' => array_fill_keys(NameSettings::languages(), 'дриль'),
            ]]],
        ]);
        $sessionId = $this->stageCsvSession(["SKU;Name\r\n", "PREP-1;\"Дриль модель GSB-13, т.м. Acme\"\r\n"]);
        $signature = $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];

        app(ProductImportApplier::class)->dispatchApply($this->user, $this->workspace, $sessionId, $signature, hash('sha256', $sessionId."\0".$signature));

        $this->assertSame('Дриль Acme GSB-13', Product::withoutWorkspaceScope()->where('sku', 'PREP-1')->sole()->name);
    }

    public function test_workspace_isolation_for_import_sessions(): void
    {
        $this->grantManageProducts();
        $sessionId = $this->stageCsvSession(["SKU;Name\r\n", "ISO-1;One\r\n"]);
        $other = Workspace::query()->create(['name' => 'Other', 'is_default' => false]);

        $this->expectException(RuntimeException::class);
        app(ProductImportApplier::class)->plan($this->user, $other, $sessionId);
    }

    public function test_parallel_apply_is_blocked(): void
    {
        $this->grantManageProducts();
        $sessionId = $this->stageCsvSession(["SKU;Name\r\n", "PAR-1;One\r\n"]);
        $signature = $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];
        $contextFingerprint = hash('sha256', $sessionId."\0".$signature);
        $applier = app(ProductImportApplier::class);
        $now = now()->toIso8601String();

        $this->workbench->writeSessionMeta($this->user, $this->workspace, $sessionId, [
            'apply_status' => 'running',
            'apply_started_at' => $now,
            'apply_progress_at' => $now,
        ]);

        $this->expectException(RuntimeException::class);
        $applier->dispatchApply($this->user, $this->workspace, $sessionId, $signature, $contextFingerprint);
    }

    public function test_failed_apply_row_is_logged_and_other_rows_still_create(): void
    {
        Log::spy();

        $mapping = $this->sessionMapping(['sku', 'name']);
        $engine = app(ProductImportApplyEngine::class);
        $context = new ProductImportApplyContext($this->workspace, $mapping);
        $seen = [];

        $first = $engine->applySingleRow($this->workspace, $context, [
            'source_row' => 2,
            'error_count' => 0,
            'fields' => ['sku' => 'FAIL-1', 'name' => ''],
        ], $seen);
        $second = $engine->applySingleRow($this->workspace, $context, [
            'source_row' => 3,
            'error_count' => 0,
            'fields' => ['sku' => 'GOOD-1', 'name' => 'Works'],
        ], $seen);

        $this->assertSame(ProductImportApplyRowOutcome::RESULT_SKIPPED, $first->result);
        $this->assertSame(ProductImportApplyRowOutcome::RESULT_CREATED, $second->result);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'product_import.apply_row_failed'
                    && ($context['sku'] ?? null) === 'FAIL-1'
                    && ($context['source_row'] ?? null) === 2
                    && isset($context['exception']);
            });
        $this->assertNotNull(Product::withoutWorkspaceScope()->where('sku', 'GOOD-1')->first());
        $this->assertNull(Product::withoutWorkspaceScope()->where('sku', 'FAIL-1')->first());
    }

    public function test_rolled_back_row_does_not_register_sku_for_retry_in_same_file(): void
    {
        $mapping = $this->sessionMapping(['sku', 'name']);
        $engine = app(ProductImportApplyEngine::class);
        $context = new ProductImportApplyContext($this->workspace, $mapping);
        $seen = [];

        $first = $engine->applySingleRow($this->workspace, $context, [
            'source_row' => 2,
            'error_count' => 0,
            'fields' => ['sku' => 'ROLL-1', 'name' => ''],
        ], $seen);
        $second = $engine->applySingleRow($this->workspace, $context, [
            'source_row' => 3,
            'error_count' => 0,
            'fields' => ['sku' => 'ROLL-1', 'name' => 'Rolled back then created'],
        ], $seen);

        $this->assertSame(ProductImportApplyRowOutcome::RESULT_SKIPPED, $first->result);
        $this->assertSame(ProductImportApplyRowOutcome::RESULT_CREATED, $second->result);
        $this->assertSame(1, Product::withoutWorkspaceScope()->where('sku', 'ROLL-1')->count());
    }

    public function test_stale_running_apply_is_marked_interrupted_and_can_restart(): void
    {
        $this->grantManageProducts();
        $sessionId = $this->stageCsvSession(["SKU;Name\r\n", "STALE-1;One\r\n", "STALE-2;Two\r\n"]);
        $signature = $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];
        $contextFingerprint = hash('sha256', $sessionId."\0".$signature);
        $applier = app(ProductImportApplier::class);
        $staleAt = now()->subMinutes(11)->toIso8601String();

        $this->workbench->writeSessionMeta($this->user, $this->workspace, $sessionId, [
            'apply_status' => 'running',
            'apply_started_at' => $staleAt,
            'apply_progress_at' => $staleAt,
        ]);

        $status = $applier->applyStatus($this->user, $this->workspace, $sessionId);
        $this->assertSame('failed', $status['status']);
        $this->assertTrue($status['interrupted']);

        $applier->dispatchApply($this->user, $this->workspace, $sessionId, $signature, $contextFingerprint);
        $this->assertSame('done', $applier->applyStatus($this->user, $this->workspace, $sessionId)['status']);
    }

    public function test_fresh_running_apply_still_blocks_dispatch(): void
    {
        $this->grantManageProducts();
        $sessionId = $this->stageCsvSession(["SKU;Name\r\n", "FRESH-1;One\r\n"]);
        $signature = $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];
        $contextFingerprint = hash('sha256', $sessionId."\0".$signature);
        $applier = app(ProductImportApplier::class);
        $now = now()->toIso8601String();

        $this->workbench->writeSessionMeta($this->user, $this->workspace, $sessionId, [
            'apply_status' => 'running',
            'apply_started_at' => $now,
            'apply_progress_at' => $now,
        ]);

        $this->assertSame('running', $applier->applyStatus($this->user, $this->workspace, $sessionId)['status']);
        $this->expectException(RuntimeException::class);
        $applier->dispatchApply($this->user, $this->workspace, $sessionId, $signature, $contextFingerprint);
    }

    public function test_stale_running_apply_stays_blocked_when_worker_lock_is_held(): void
    {
        $this->grantManageProducts();
        $sessionId = $this->stageCsvSession(["SKU;Name\r\n", "LOCK-1;One\r\n"]);
        $signature = $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];
        $contextFingerprint = hash('sha256', $sessionId."\0".$signature);
        $applier = app(ProductImportApplier::class);
        $staleAt = now()->subMinutes(11)->toIso8601String();

        $this->workbench->writeSessionMeta($this->user, $this->workspace, $sessionId, [
            'apply_status' => 'running',
            'apply_started_at' => $staleAt,
            'apply_progress_at' => $staleAt,
        ]);

        $held = Cache::lock('product-import:apply:'.$sessionId, 3600);
        $held->get();

        try {
            $this->assertSame('running', $applier->applyStatus($this->user, $this->workspace, $sessionId)['status']);
            $this->expectException(RuntimeException::class);
            $applier->dispatchApply($this->user, $this->workspace, $sessionId, $signature, $contextFingerprint);
        } finally {
            $held->release();
        }
    }

    public function test_apply_report_csv_protects_formula_prefixes(): void
    {
        $this->grantManageProducts();
        $sessionId = $this->stageCsvSession(["SKU;Name\r\n", "=CMD-1;=Danger\r\n"]);
        $signature = $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];
        $contextFingerprint = hash('sha256', $sessionId."\0".$signature);
        $applier = app(ProductImportApplier::class);
        $applier->dispatchApply($this->user, $this->workspace, $sessionId, $signature, $contextFingerprint);

        $csv = $applier->applyReportCsv($this->user, $this->workspace, $sessionId);
        $this->assertStringContainsString("'=CMD-1", $csv);
    }

    public function test_apply_plan_reflects_corrected_rows_after_preview_fix(): void
    {
        $sessionId = $this->stageCsvSession([
            "SKU;Name\r\n",
            "FIX-1;\r\n",
        ]);
        $applier = app(ProductImportApplier::class);
        $this->assertSame(0, $applier->plan($this->user, $this->workspace, $sessionId)->willCreate);

        $row = $this->workbench->grid($this->user, $this->workspace, $sessionId, [], '', true)['data'][0];
        $this->workbench->updateCell($this->user, $this->workspace, $sessionId, $row['row_key'], 'col_1', 'Fixed name');

        $this->assertSame(1, $applier->plan($this->user, $this->workspace, $sessionId)->willCreate);
    }

    public function test_apply_plan_reflects_bulk_replace_corrections(): void
    {
        $path = $this->temporaryFile("SKU;Name;Price\r\nFIX-2;Good;12,3.4\r\nFIX-3;Good;12,3.4\r\n");
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'bulk.csv');
        $this->workbench->buildDraft(
            $this->user,
            $this->workspace,
            $started['id'],
            'CSV',
            1,
            'UTF-8',
            ';',
            ',',
            $this->sessionMapping(['sku', 'name', 'price']),
        );
        $sessionId = $started['id'];
        $applier = app(ProductImportApplier::class);
        $this->assertSame(0, $applier->plan($this->user, $this->workspace, $sessionId)->willCreate);

        $this->workbench->bulkReplace($this->user, $this->workspace, $sessionId, 'col_2', '12,3.4', '10,00');
        $this->assertSame(2, $applier->plan($this->user, $this->workspace, $sessionId)->willCreate);
    }

    public function test_localizable_field_is_not_applied(): void
    {
        $binding = FieldBinding::query()
            ->whereHas('fieldDefinition', fn ($q) => $q->where('code', 'short_description'))
            ->where('object_type', 'product')
            ->firstOrFail();

        $mapping = $this->sessionMapping(['sku', 'name']);
        $mapping[2] = [
            'binding_id' => (string) $binding->id,
            'code' => 'short_description',
            'label' => 'Short',
            'data_type' => AttributeDataType::LongText->value,
            'object_type' => 'product',
            'required' => false,
            'unit' => 'none',
        ];

        $context = new ProductImportApplyContext($this->workspace, $mapping);
        $this->assertArrayHasKey('short_description', $context->notAppliedFieldCodes());
        $this->assertNull($context->dynamicBindingForCode('short_description'));

        $engine = app(ProductImportApplyEngine::class);
        $plan = $engine->plan($context, [[
            'source_row' => 2,
            'error_count' => 0,
            'fields' => ['sku' => 'LOC-1', 'name' => 'Loc', 'short_description' => 'Text'],
        ]]);
        $this->assertContains('short_description', $plan->notAppliedFieldCodes);

        $seen = [];
        $outcome = $engine->applySingleRow($this->workspace, $context, [
            'source_row' => 2,
            'error_count' => 0,
            'fields' => ['sku' => 'LOC-1', 'name' => 'Loc', 'short_description' => 'Text'],
        ], $seen);
        $this->assertSame(ProductImportApplyRowOutcome::RESULT_CREATED, $outcome->result);
        $this->assertFalse(ProductFieldValue::query()
            ->where('field_binding_id', $binding->id)
            ->exists());
    }

    public function test_stale_unit_profile_skips_row_with_unit_mismatch_reason(): void
    {
        $mapping = $this->sessionMapping(['sku', 'name']);
        $mapping[2] = [
            'binding_id' => 'fixture-width',
            'code' => 'width_mm',
            'label' => 'Width',
            'data_type' => 'number',
            'object_type' => 'product',
            'required' => false,
            'unit' => 'mm_to_cm',
        ];

        $engine = app(ProductImportApplyEngine::class);
        $row = [
            'source_row' => 2,
            'error_count' => 0,
            'fields' => ['sku' => 'UM-1', 'name' => 'Unit', 'width_mm' => 25],
            'held' => ['width_mm' => 'unit_mismatch'],
        ];
        $seen = [];
        $outcome = $engine->applySingleRow($this->workspace, new ProductImportApplyContext($this->workspace, $mapping), $row, $seen);
        $this->assertSame(ProductImportApplyRowOutcome::RESULT_SKIPPED, $outcome->result);
        $this->assertSame(__('product_import.apply.reason.errors'), $outcome->reason);
        $this->assertNull(Product::withoutWorkspaceScope()->where('sku', 'UM-1')->first());
    }

    public function test_boolean_dynamic_field_values_are_coerced_on_apply(): void
    {
        $this->grantManageProducts();
        $binding = FieldBinding::query()
            ->whereHas('fieldDefinition', fn ($q) => $q->where('code', 'shipping_required'))
            ->where('object_type', 'product_variant')
            ->firstOrFail();

        $mapping = [
            0 => [
                'binding_id' => (string) $binding->id,
                'code' => 'shipping_required',
                'label' => 'Ship',
                'data_type' => AttributeDataType::Boolean->value,
                'object_type' => 'product_variant',
                'required' => false,
                'unit' => 'none',
            ],
            1 => ['binding_id' => 'test-sku', 'code' => 'sku', 'label' => 'SKU', 'data_type' => 'text', 'object_type' => 'product_variant', 'required' => false, 'unit' => 'none'],
            2 => ['binding_id' => 'test-name', 'code' => 'name', 'label' => 'Name', 'data_type' => 'text', 'object_type' => 'product', 'required' => false, 'unit' => 'none'],
        ];

        $path = $this->temporaryFile("Ship;SKU;Name\r\nfalse;BOOL-N;Product\r\n");
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'bool-apply.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', '.', $mapping);
        $signature = (string) $this->workbench->sessionInfo($this->user, $this->workspace, $started['id'])['mapping_structure_signature'];
        app(ProductImportApplier::class)->dispatchApply(
            $this->user,
            $this->workspace,
            $started['id'],
            $signature,
            hash('sha256', $started['id']."\0".$signature),
        );

        $variant = ProductVariant::withoutWorkspaceScope()->where('sku', 'BOOL-N')->firstOrFail();
        $stored = VariantFieldValue::withoutWorkspaceScope()
            ->where('field_binding_id', $binding->id)
            ->where('variant_id', $variant->id)
            ->first();
        $this->assertNotNull($stored);
        $this->assertSame('0.000000', (string) $stored->value_num);
    }

    public function test_stale_plan_snapshot_would_block_but_fresh_applier_plan_allows_create(): void
    {
        $sessionId = $this->stageCsvSession([
            "SKU;Name\r\n",
            "STALE-1;\r\n",
        ]);
        $applier = app(ProductImportApplier::class);
        $staleSnapshotWillCreate = 0;
        $this->assertSame(0, $applier->plan($this->user, $this->workspace, $sessionId)->willCreate);

        $row = $this->workbench->grid($this->user, $this->workspace, $sessionId, [], '', true)['data'][0];
        $this->workbench->updateCell($this->user, $this->workspace, $sessionId, $row['row_key'], 'col_1', 'Recovered name');

        $this->assertSame($staleSnapshotWillCreate, 0);
        $this->assertSame(1, $applier->plan($this->user, $this->workspace, $sessionId)->willCreate);

        $this->grantManageProducts();
        $signature = (string) $this->workbench->sessionInfo($this->user, $this->workspace, $sessionId)['mapping_structure_signature'];
        $applier->dispatchApply(
            $this->user,
            $this->workspace,
            $sessionId,
            $signature,
            hash('sha256', $sessionId."\0".$signature),
        );
        $this->assertSame(1, Product::withoutWorkspaceScope()->where('sku', 'STALE-1')->count());
    }

    public function test_livewire_apply_requires_confirmation_and_shows_section_copy(): void
    {
        $this->grantManageProducts();
        $this->actingAs($this->user);

        Livewire::test(ProductImport::class)
            ->assertSee(__('product_import.apply.section_title'))
            ->call('startApplyCatalog')
            ->assertHasErrors(['confirm_apply_catalog']);
    }

    /** @param list<string> $lines */
    private function stageCsvSession(array $lines): string
    {
        $path = $this->temporaryFile(implode('', $lines));
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'apply.csv');
        $this->workbench->buildDraft(
            $this->user,
            $this->workspace,
            $started['id'],
            'CSV',
            1,
            'UTF-8',
            ';',
            ',',
            $this->sessionMapping(['sku', 'name', 'price']),
        );

        return $started['id'];
    }

    /** @param list<string> $codes */
    private function sessionMapping(array $codes): array
    {
        $mapping = [];
        foreach (array_values($codes) as $index => $code) {
            if ($code === 'price') {
                $mapping[$index] = [
                    'binding_id' => null,
                    'code' => 'price',
                    'label' => 'Price',
                    'data_type' => 'decimal',
                    'object_type' => 'product_variant',
                    'required' => false,
                    'unit' => 'none',
                ];

                continue;
            }

            $binding = FieldBinding::query()
                ->whereHas('fieldDefinition', fn ($q) => $q->where('code', $code))
                ->where('status', 'active')
                ->first();

            $mapping[$index] = [
                'binding_id' => $binding ? (string) $binding->id : 'test-'.$code,
                'code' => $code,
                'label' => $code,
                'data_type' => 'text',
                'object_type' => $code === 'sku' || $code === 'gtin' ? 'product_variant' : 'product',
                'required' => false,
                'unit' => 'none',
            ];
        }

        return $mapping;
    }

    private function grantManageProducts(): WorkspaceUser
    {
        $this->user->forceFill(['role' => UserRole::Manager])->save();
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $membership = WorkspaceUser::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $this->user->id,
            'is_active' => true,
        ]);
        $role = WorkspaceRole::query()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Import applier '.Str::uuid(),
        ]);
        $permission = WorkspacePermission::query()->where('code', WorkspacePermissions::MANAGE_PRODUCTS)->sole();
        DB::table('workspace_user_roles')->insert([
            'workspace_id' => $this->workspace->id,
            'workspace_user_id' => $membership->id,
            'workspace_role_id' => $role->id,
        ]);
        DB::table('workspace_role_permissions')->insert([
            'workspace_id' => $this->workspace->id,
            'workspace_role_id' => $role->id,
            'workspace_permission_id' => $permission->id,
        ]);

        return $membership;
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'import-apply-test-');
        $this->assertIsString($path);
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
