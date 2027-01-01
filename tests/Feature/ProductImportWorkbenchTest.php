<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\ProductImport;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Models\WorkspaceImportAlias;
use App\Models\WorkspacePermission;
use App\Models\WorkspaceRole;
use App\Models\WorkspaceUser;
use App\Services\ProductImport\ProductImportApplier;
use App\Services\ProductImport\ProductImportWorkbench;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\FieldDefinitionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class ProductImportWorkbenchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Workspace $workspace;

    /** @var list<string> */
    private array $temporaryFiles = [];

    private ProductImportWorkbench $workbench;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->firstOrFail();
        app(WorkspaceContext::class)->reset();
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

    public function test_utf8_bom_csv_preserves_identifiers_validates_all_errors_and_keeps_corrections_separate(): void
    {
        $csv = "\xEF\xBB\xBFSKU;Name;Price;GTIN\r\n"
            ."0000123;\"Коляска; \"\"Комфорт\"\"\";12 345,50;04812345678901\r\n"
            ."0000124;;12,3.4;00123456789012\r\n"
            ."SKU-03;Автокрісло Demo;4599,99;04812345678918\r\n";
        $path = $this->temporaryFile($csv);
        $before = $this->catalogSnapshot();

        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'supplier.csv');
        $preview = $this->workbench->preview($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';');

        $this->assertSame(['SKU', 'Name', 'Price', 'GTIN'], $preview['headers']);
        $this->assertSame(2, $preview['sample'][0]['source_row']);
        $this->assertSame('Коляска; "Комфорт"', $preview['sample'][0]['values'][1]);

        $this->workbench->buildDraft(
            $this->user,
            $this->workspace,
            $started['id'],
            'CSV',
            1,
            'UTF-8',
            ';',
            ',',
            $this->mapping(),
        );

        $firstPage = $this->workbench->grid($this->user, $this->workspace, $started['id'], [
            'page' => 1,
            'size' => 1,
        ], '', false);
        $samePage = $this->workbench->grid($this->user, $this->workspace, $started['id'], [
            'page' => 1,
            'size' => 1,
        ], '', false);
        $secondPage = $this->workbench->grid($this->user, $this->workspace, $started['id'], [
            'page' => 2,
            'size' => 1,
        ], '', false);

        $this->assertSame(3, $firstPage['total_rows']);
        $this->assertSame(3, $firstPage['last_page']);
        $this->assertSame($firstPage['data'][0]['row_key'], $samePage['data'][0]['row_key']);
        $this->assertSame(2, $firstPage['data'][0]['source_row']);
        $this->assertSame('0000123', $firstPage['data'][0]['col_0']);
        $this->assertSame(3, $secondPage['data'][0]['source_row']);
        $this->assertStringContainsString('12,3.4', $secondPage['data'][0]['_errors_text'],
            'The decimal error should retain the original source value regardless of the active UI locale.');

        $errorRows = $this->workbench->grid($this->user, $this->workspace, $started['id'], [], '', true);
        $this->assertSame(1, $errorRows['total_rows']);
        $this->assertGreaterThanOrEqual(2, count($errorRows['data'][0]['_errors']));

        $sorted = $this->workbench->grid($this->user, $this->workspace, $started['id'], [
            'page' => 1,
            'size' => 10,
            'sorters' => [['field' => 'col_0', 'dir' => 'desc']],
        ], '', false);
        $this->assertSame('SKU-03', $sorted['data'][0]['col_0']);

        $filtered = $this->workbench->grid($this->user, $this->workspace, $started['id'], [
            'page' => 1,
            'size' => 10,
            'filter' => [['field' => 'col_1', 'type' => 'like', 'value' => 'Автокрісло']],
        ], '', false);
        $this->assertSame(1, $filtered['total_rows']);
        $this->assertSame(4, $filtered['data'][0]['source_row']);

        $this->workbench->updateCell($this->user, $this->workspace, $started['id'], $secondPage['data'][0]['row_key'], 'col_1', 'Ліжечко');
        $this->workbench->updateCell($this->user, $this->workspace, $started['id'], $secondPage['data'][0]['row_key'], 'col_2', '1 234,50');
        $this->assertSame(1, $this->workbench->bulkReplace($this->user, $this->workspace, $started['id'], 'col_1', 'АВТО', 'Товар'));

        $summary = $this->workbench->summary($this->user, $this->workspace, $started['id']);
        $this->assertSame(3, $summary['ready']);
        $this->assertSame(0, $summary['errors']);
        $this->assertGreaterThan(0, $summary['browser_payload_bytes']);
        $correctedRows = $this->workbench->grid($this->user, $this->workspace, $started['id'], ['page' => 1, 'size' => 10], '', false);
        $this->assertStringContainsString('1234.50', $correctedRows['data'][1]['_normalized_text']);

        $directory = 'product-imports/'.$this->workspace->getKey().'/'.$this->user->getAuthIdentifier().'/'.$started['id'];
        $this->assertSame($csv, Storage::disk('local')->get($directory.'/source.csv'));
        $originalRows = array_map(
            fn (string $line): array => json_decode($line, true),
            array_filter(explode("\n", trim(Storage::disk('local')->get($directory.'/rows.jsonl')))),
        );
        $fixes = json_decode(Storage::disk('local')->get($directory.'/corrections.json'), true);
        $this->assertSame('12,3.4', $originalRows[1]['original'][2]);
        $this->assertSame('1 234,50', $fixes[$secondPage['data'][0]['row_key']][2]);
        $this->assertSame('12,3.4', $originalRows[1]['original'][2], 'Edits must not replace the original staged value.');
        $this->assertSame($before, $this->catalogSnapshot(), 'Preview and draft edits must not write to catalogue tables.');
    }

    public function test_utf8_bom_remains_authoritative_when_detection_sample_ends_mid_character(): void
    {
        $header = "\xEF\xBB\xBFАртикул;Назва\r\n";
        $paddingLength = 65_535 - strlen($header);
        $csv = $header.str_repeat('A', $paddingLength)."А\r\n";
        $path = $this->temporaryFile($csv);

        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'large-utf8-bom.csv');

        $this->assertSame('UTF-8', $started['suggested_encoding']);
    }

    public function test_windows_1251_and_supplier_profiles_are_scoped_to_user_and_workspace(): void
    {
        $utf8 = "Артикул;Назва\r\n000045;Демо\r\n";
        $windows1251 = iconv('UTF-8', 'Windows-1251', $utf8);
        $this->assertIsString($windows1251);
        $path = $this->temporaryFile($windows1251);

        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'supplier-cp1251.csv');
        $this->assertSame('Windows-1251', $started['suggested_encoding']);
        $this->assertSame(';', $started['suggested_delimiter']);

        $preview = $this->workbench->preview($this->user, $this->workspace, $started['id'], 'CSV', 1, 'Windows-1251', ';');
        $this->assertSame(['Артикул', 'Назва'], $preview['headers']);

        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'Windows-1251', ';', ',', []);
        $this->workbench->saveProfile($this->user, $this->workspace, 'Supplier CP1251', [
            'sheet' => 'CSV',
            'header_row' => 1,
            'encoding' => 'Windows-1251',
            'delimiter' => ';',
            'decimal_separator' => ',',
            'mapping' => [0 => 'binding-sku'],
            'unit_conversions' => [1 => 'g_to_kg'],
        ]);

        $profiles = $this->workbench->profiles($this->user, $this->workspace);
        $this->assertCount(1, $profiles);
        $profile = array_values($profiles)[0];
        $this->assertSame('CSV', $profile['sheet']);
        $this->assertSame(1, $profile['header_row']);
        $this->assertSame('Windows-1251', $profile['encoding']);
        $this->assertSame(';', $profile['delimiter']);
        $this->assertSame(',', $profile['decimal_separator']);
        $this->assertSame([0 => 'binding-sku'], $profile['mapping']);
        $this->assertSame([1 => 'g_to_kg'], $profile['unit_conversions']);

        $otherUser = User::factory()->create();
        $this->assertSame([], $this->workbench->profiles($otherUser, $this->workspace));

        try {
            $this->workbench->sessionInfo($otherUser, $this->workspace, $started['id']);
            $this->fail('Another user must not read this import session.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $otherWorkspace = new Workspace(['name' => 'Other workspace']);
        $otherWorkspace->setAttribute('id', (string) Str::uuid());
        try {
            $this->workbench->sessionInfo($this->user, $otherWorkspace, $started['id']);
            $this->fail('Another workspace must not read this import session.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
    }

    public function test_workspace_member_with_manage_products_can_open_product_import_page(): void
    {
        $this->user->forceFill(['role' => UserRole::Manager])->save();
        $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $this->actingAs($this->user);

        Livewire::test(ProductImport::class)->assertSee(__('product_import.title'));
    }

    public function test_legacy_admin_without_manage_products_cannot_read_import_profiles_or_staging(): void
    {
        $this->user->forceFill(['role' => UserRole::Admin])->save();
        $otherWorkspace = Workspace::query()->create([
            'name' => 'Foreign import workspace',
            'is_default' => false,
        ]);
        $storage = Storage::disk('local');
        $profilePath = 'product-import-profiles/'.$otherWorkspace->getKey().'/'.$this->user->getAuthIdentifier().'.json';
        $stagingPath = 'product-imports/'.$otherWorkspace->getKey().'/'.$this->user->getAuthIdentifier().'/forged/session.json';
        $storage->put($profilePath, json_encode(['secret' => 'foreign supplier profile']));
        $storage->put($stagingPath, json_encode(['secret' => 'foreign staging session']));
        $profileAbsolutePath = $storage->path($profilePath);
        $stagingAbsolutePath = $storage->path($stagingPath);

        Storage::shouldReceive('disk')->never();
        $this->actingAs($this->user);

        Livewire::test(ProductImport::class)->assertForbidden();

        $this->assertFileExists($profileAbsolutePath);
        $this->assertFileExists($stagingAbsolutePath);
    }

    public function test_manage_products_permission_in_another_workspace_does_not_grant_current_workspace_access(): void
    {
        $this->user->forceFill(['role' => UserRole::Admin])->save();
        $otherWorkspace = Workspace::query()->create([
            'name' => 'Authorized foreign workspace',
            'is_default' => false,
        ]);
        $this->grantWorkspacePermission($otherWorkspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $this->actingAs($this->user);

        Livewire::test(ProductImport::class)->assertForbidden();
    }

    public function test_livewire_actions_recheck_permission_before_reading_tampered_import_state(): void
    {
        $this->user->forceFill(['role' => UserRole::Admin])->save();
        $membership = $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $this->actingAs($this->user);

        $component = Livewire::test(ProductImport::class)
            ->set('data.workspace_id', (string) Str::uuid());

        DB::table('workspace_user_roles')->where('workspace_user_id', $membership->getKey())->delete();

        Storage::shouldReceive('disk')->never();
        $component->call('gridData')->assertForbidden();
    }

    public function test_livewire_workspace_state_cannot_read_another_workspace_import_session(): void
    {
        $this->user->forceFill(['role' => UserRole::Admin])->save();
        $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $this->actingAs($this->user);

        $otherWorkspace = new Workspace(['name' => 'Other workspace']);
        $otherWorkspace->setAttribute('id', (string) Str::uuid());
        $path = $this->temporaryFile("SKU;Name\r\n000456;Foreign draft\r\n");
        $started = $this->workbench->begin($this->user, $otherWorkspace, $path, 'csv', 'foreign.csv');

        $foreignSessionId = $started['id'];
        $localDisk = \Mockery::mock(Storage::disk('local'))->makePartial();
        $foreignPath = fn (...$arguments): bool => str_contains((string) ($arguments[0] ?? ''), $foreignSessionId);
        $localDisk->shouldNotReceive('exists')->withArgs($foreignPath);
        $localDisk->shouldNotReceive('get')->withArgs($foreignPath);
        $localDisk->shouldNotReceive('readStream')->withArgs($foreignPath);
        Storage::shouldReceive('disk')->with('local')->andReturn($localDisk);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(ProductImport::class)
            ->set('data.workspace_id', (string) $otherWorkspace->getKey())
            ->set('sourceSessionId', $foreignSessionId);
    }

    public function test_xlsx_supports_multiple_sheets_late_headers_and_preserves_excel_row_number(): void
    {
        $path = $this->temporaryFile('');
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Инструкция');
        $writer->addRow(Row::fromValues(['Инструкция по прайсу']));
        $writer->addRow(Row::fromValues(['Не импортировать эти данные']));
        $writer->addNewSheetAndMakeItCurrent();
        $writer->getCurrentSheet()->setName('Прайс поставщика');
        $writer->addRow(Row::fromValues(['Прайс на 29.11.2026']));
        $writer->addRow(Row::fromValues(['Валюта: UAH']));
        $writer->addRow(Row::fromValues(['SKU', 'Name', 'Price']));
        $writer->addRow(Row::fromValues(['0000789', 'Коляска Demo', '1234,50']));
        $writer->close();

        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'xlsx', 'supplier.xlsx');
        $this->assertSame(['Инструкция', 'Прайс поставщика'], $started['sheets']);
        $this->assertSame(3, $this->workbench->suggestHeaderRowForSheet(
            $this->user,
            $this->workspace,
            $started['id'],
            'Прайс поставщика',
            'UTF-8',
            ',',
        ));

        $preview = $this->workbench->preview($this->user, $this->workspace, $started['id'], 'Прайс поставщика', 3, 'UTF-8', ',');
        $this->assertSame(['SKU', 'Name', 'Price'], $preview['headers']);
        $this->assertSame(4, $preview['sample'][0]['source_row']);

        $this->workbench->buildDraft(
            $this->user,
            $this->workspace,
            $started['id'],
            'Прайс поставщика',
            3,
            'UTF-8',
            ',',
            ',',
            $this->mapping([0 => 'sku', 1 => 'name', 2 => 'price']),
        );
        $page = $this->workbench->grid($this->user, $this->workspace, $started['id'], ['page' => 1, 'size' => 10], '', false);
        $this->assertSame(4, $page['data'][0]['source_row']);
        $this->assertSame('0000789', $page['data'][0]['col_0']);
    }

    public function test_livewire_cannot_turn_client_file_state_into_a_local_storage_path(): void
    {
        $this->user->forceFill(['role' => UserRole::Admin])->save();
        $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $this->actingAs($this->user);

        Livewire::test(ProductImport::class)
            ->set('data.source_file', '../../.env')
            ->call('inspectSource')
            ->assertSet('sourceSessionId', null);

        $this->assertSame([], Storage::disk('local')->allFiles('product-imports'));
    }

    public function test_unit_conversion_is_previewed_without_changing_the_original_value(): void
    {
        $csv = "Weight;Name\r\n8500;Коляска Demo\r\n";
        $path = $this->temporaryFile($csv);
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'weight.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', '.', [
            0 => ['binding_id' => 'fixture-weight', 'code' => 'weight', 'label' => 'Weight', 'data_type' => 'decimal', 'required' => false, 'object_type' => 'product_variant', 'unit' => 'g_to_kg'],
            1 => ['binding_id' => 'fixture-name', 'code' => 'name', 'label' => 'Name', 'data_type' => 'text', 'required' => true, 'object_type' => 'product', 'unit' => 'none'],
        ]);

        $page = $this->workbench->grid($this->user, $this->workspace, $started['id'], ['page' => 1, 'size' => 10], '', false);
        $directory = 'product-imports/'.$this->workspace->getKey().'/'.$this->user->getAuthIdentifier().'/'.$started['id'];

        $this->assertSame('8500', $page['data'][0]['col_0']);
        $this->assertSame('Weight: 8.5 '.MeasureUnits::symbol('kg', app()->getLocale()), $page['data'][0]['_normalized_text']);
        $this->assertSame($csv, Storage::disk('local')->get($directory.'/source.csv'));
        $this->assertSame(1, $this->workbench->summary($this->user, $this->workspace, $started['id'])['ready']);
    }

    public function test_rebuilding_unchanged_draft_preserves_corrections_but_changed_mapping_invalidates_them(): void
    {
        $csv = "SKU;Name;Price\r\nBP-001;Original title;not-a-price\r\n";
        $path = $this->temporaryFile($csv);
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'corrections.csv');
        $mapping = $this->mapping();
        $preview = $this->workbench->preview($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';');
        $signature = $this->workbench->mappingStructureSignature('CSV', 1, 'UTF-8', ';', $preview['headers']);

        $this->workbench->buildDraft(
            $this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', ',', $mapping, $signature,
        );
        $initial = $this->workbench->grid($this->user, $this->workspace, $started['id'], [], '', false);
        $this->assertCount(1, $initial['data'][0]['_errors']);

        $rowKey = $initial['data'][0]['row_key'];
        $this->workbench->updateCell($this->user, $this->workspace, $started['id'], $rowKey, 'col_1', 'Коляска виправлена');
        $this->workbench->updateCell($this->user, $this->workspace, $started['id'], $rowKey, 'col_2', '1999,00');

        $beforeRebuild = $this->workbench->grid($this->user, $this->workspace, $started['id'], [], '', false)['data'][0];
        $summaryBefore = $this->workbench->summary($this->user, $this->workspace, $started['id']);
        $reportBefore = $this->workbench->reportCsv($this->user, $this->workspace, $started['id']);
        $this->assertSame('Коляска виправлена', $beforeRebuild['col_1']);
        $this->assertSame('1999,00', $beforeRebuild['col_2']);
        $this->assertStringContainsString('1999.00', $beforeRebuild['_normalized_text']);
        $this->assertSame(1, $summaryBefore['ready']);
        $this->assertSame(0, $summaryBefore['errors']);

        $this->workbench->buildDraft(
            $this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', ',', $mapping, $signature,
        );

        $afterRebuild = $this->workbench->grid($this->user, $this->workspace, $started['id'], [], '', false)['data'][0];
        $summaryAfter = $this->workbench->summary($this->user, $this->workspace, $started['id']);
        $this->assertSame('Коляска виправлена', $afterRebuild['col_1']);
        $this->assertSame('1999,00', $afterRebuild['col_2']);
        $this->assertStringContainsString('1999.00', $afterRebuild['_normalized_text']);
        $this->assertSame('', $afterRebuild['_errors_text']);
        $this->assertSame(
            array_intersect_key($summaryBefore, array_flip(['ready', 'errors', 'warnings', 'total'])),
            array_intersect_key($summaryAfter, array_flip(['ready', 'errors', 'warnings', 'total'])),
        );
        $this->assertSame($reportBefore, $this->workbench->reportCsv($this->user, $this->workspace, $started['id']));

        $changedMapping = $this->mapping([0 => 'sku', 1 => 'name', 2 => 'gtin']);
        $this->workbench->buildDraft(
            $this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', ',', $changedMapping, $signature,
        );

        $afterMappingChange = $this->workbench->grid($this->user, $this->workspace, $started['id'], [], '', false)['data'][0];
        $summaryAfterMappingChange = $this->workbench->summary($this->user, $this->workspace, $started['id']);
        $this->assertSame('Original title', $afterMappingChange['col_1']);
        $this->assertSame('not-a-price', $afterMappingChange['col_2']);
        $this->assertSame(1, $summaryAfterMappingChange['ready']);
        $this->assertSame(0, $summaryAfterMappingChange['errors']);
    }

    public function test_report_csv_neutralizes_formula_like_source_headers_without_changing_the_source(): void
    {
        $csv = "\xEF\xBB\xBF=1+1;+1+1;-1+1;@SUM(A1:A2);Ordinary\r\n1;2;3;4;safe\r\n";
        $path = $this->temporaryFile($csv);
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'formula-headers.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', '.', []);

        $report = $this->workbench->reportCsv($this->user, $this->workspace, $started['id']);
        $headerLine = preg_split('/\r\n|\n|\r/', trim($report))[0];
        $headers = str_getcsv($headerLine);
        $meta = $this->workbench->sessionInfo($this->user, $this->workspace, $started['id']);
        $source = Storage::disk('local')->get(
            'product-imports/'.$this->workspace->getKey().'/'.$this->user->getAuthIdentifier().'/'.$started['id'].'/source.csv',
        );

        $this->assertSame(
            ['row_key', 'source_row', 'status', 'errors', 'warnings', "'=1+1", "'+1+1", "'-1+1", "'@SUM(A1:A2)", 'Ordinary'],
            $headers,
        );
        $this->assertSame(['=1+1', '+1+1', '-1+1', '@SUM(A1:A2)', 'Ordinary'], array_values($meta['headers']));
        $this->assertSame($csv, $source);
        $this->assertSame($csv, file_get_contents($path));
    }

    public function test_report_csv_neutralizes_formula_like_source_values(): void
    {
        $csv = "SKU;Name;Price\r\n=1+1;Widget;1234,50\r\n+2;Widget Two;999,00\r\n";
        $path = $this->temporaryFile($csv);
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'formula-like.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', ',', []);

        $report = $this->workbench->reportCsv($this->user, $this->workspace, $started['id']);

        $this->assertStringContainsString("'=1+1", $report);
        $this->assertStringContainsString("'+2", $report);
    }

    public function test_invalid_extensions_oversize_and_unsafe_xlsx_are_rejected_before_staging(): void
    {
        $before = $this->catalogSnapshot();

        $path = $this->temporaryFile('not a workbook');
        $this->expectRuntimeErrorFor(fn () => $this->workbench->begin($this->user, $this->workspace, $path, 'xls', 'supplier.xls'));

        $oversizePath = $this->temporaryFile('');
        $stream = fopen($oversizePath, 'wb');
        $this->assertIsResource($stream);
        ftruncate($stream, ProductImportWorkbench::MAX_FILE_BYTES + 1);
        fclose($stream);
        $this->expectRuntimeErrorFor(fn () => $this->workbench->begin($this->user, $this->workspace, $oversizePath, 'csv', 'oversize.csv'));

        $corrupt = $this->temporaryFile('plain text');
        $this->expectRuntimeErrorFor(fn () => $this->workbench->begin($this->user, $this->workspace, $corrupt, 'xlsx', 'corrupt.xlsx'));

        $macro = $this->zipFile(['xl/vbaProject.bin' => 'synthetic macro marker']);
        $this->expectRuntimeErrorFor(fn () => $this->workbench->begin($this->user, $this->workspace, $macro, 'xlsx', 'macro.xlsx'));

        $formula = $this->zipFile([
            '[Content_Types].xml' => '<Types/>',
            'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c><f>SUM(A1:A2)</f><v>3</v></c></row></sheetData></worksheet>',
        ]);
        $this->expectRuntimeErrorFor(fn () => $this->workbench->begin($this->user, $this->workspace, $formula, 'xlsx', 'formula.xlsx'));

        $zipBomb = $this->zipFile(['xl/sharedStrings.xml' => str_repeat('A', 1_000_000)]);
        $this->expectRuntimeErrorFor(fn () => $this->workbench->begin($this->user, $this->workspace, $zipBomb, 'xlsx', 'zip-bomb.xlsx'));

        $this->assertSame($before, $this->catalogSnapshot(), 'Rejected files must not write to catalogue tables.');
    }

    public function test_livewire_cannot_replace_the_checked_source_session_id(): void
    {
        $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $this->actingAs($this->user);

        $component = Livewire::test(ProductImport::class);

        try {
            $component->set('sourceSessionId', 'forged-source-session');
            $this->fail('A browser-provided source session id must be rejected.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('locked', strtolower($exception->getMessage()));
            $this->assertNull($component->instance()->sourceSessionId);
        }
    }

    public function test_supplier_profile_mapping_requires_the_exact_ordered_source_structure(): void
    {
        $headers = ['Артикул', 'Назва', 'Ціна'];
        $signature = $this->workbench->mappingStructureSignature('Прайс', 3, 'UTF-8', ',', $headers);

        $this->assertSame(
            $signature,
            $this->workbench->mappingStructureSignature('Прайс', 3, 'UTF-8', ',', $headers),
        );
        $this->assertNotSame(
            $signature,
            $this->workbench->mappingStructureSignature('Прайс', 3, 'UTF-8', ',', ['Ціна', 'Назва', 'Артикул']),
        );
        $this->assertNotSame(
            $signature,
            $this->workbench->mappingStructureSignature('Інший аркуш', 3, 'UTF-8', ',', $headers),
        );
        $this->assertNotSame(
            $signature,
            $this->workbench->mappingStructureSignature('Прайс', 4, 'UTF-8', ',', $headers),
        );
        $this->assertNotSame(
            $signature,
            $this->workbench->mappingStructureSignature('Прайс', 3, 'Windows-1251', ',', $headers),
        );

        $this->assertTrue($this->workbench->profileMatchesStructure([
            'mapping_structure_signature' => $signature,
        ], $signature));
        $this->assertFalse($this->workbench->profileMatchesStructure([
            'mapping' => [0 => 'binding-sku'],
        ], $signature), 'Legacy profiles without a saved structure signature must not restore index-based mappings.');

        $this->workbench->saveProfile($this->user, $this->workspace, 'Structure-bound profile', [
            'sheet' => 'Прайс',
            'header_row' => 3,
            'encoding' => 'UTF-8',
            'delimiter' => ',',
            'mapping_structure_signature' => $signature,
            'mapping' => [0 => 'binding-sku'],
        ]);

        $profile = array_values($this->workbench->profiles($this->user, $this->workspace))[0];
        $this->assertSame($signature, $profile['mapping_structure_signature']);
        $this->assertTrue($this->workbench->profileMatchesStructure($profile, $signature));
    }

    public function test_build_draft_rejects_a_mismatched_structure_before_staging_rows(): void
    {
        $path = $this->temporaryFile("Артикул;Назва;Ціна\r\n123456;Demo item;2500.00\r\n");
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'mapping-safety.csv');
        $wrongSignature = $this->workbench->mappingStructureSignature(
            'CSV',
            1,
            'UTF-8',
            ';',
            ['Ціна', 'Назва', 'Артикул'],
        );

        $this->expectRuntimeErrorFor(fn () => $this->workbench->buildDraft(
            $this->user,
            $this->workspace,
            $started['id'],
            'CSV',
            1,
            'UTF-8',
            ';',
            '.',
            [],
            $wrongSignature,
        ));

        $session = $this->workbench->sessionInfo($this->user, $this->workspace, $started['id']);
        $this->assertFalse($session['draft_ready']);
        $this->assertFalse(Storage::disk('local')->exists(
            'product-imports/'.$this->workspace->getKey().'/'.$this->user->getAuthIdentifier().'/'.$started['id'].'/rows.jsonl',
        ));
    }

    public function test_workspace_aliases_match_only_in_the_current_workspace(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        app(WorkspaceContext::class)->reset();
        $options = $this->workbench->fieldOptions();
        $this->assertArrayHasKey(ProductImportWorkbench::PRICE_TARGET_ID, $options);
        $this->assertSame(ProductImportWorkbench::PRICE_TARGET_ID, $this->workbench->suggestMappings(['price'])[0]);
        $this->assertSame(
            ProductImportWorkbench::PRICE_TARGET_ID,
            $this->workbench->suggestMappings(['Ціна'], [0 => ProductImportWorkbench::PRICE_TARGET_ID])[0],
        );

        $sku = FieldBinding::query()
            ->where('object_type', 'product_variant')
            ->whereHas('fieldDefinition', fn ($query) => $query->where('code', 'sku'))
            ->firstOrFail();

        $otherWorkspace = Workspace::query()->create([
            'name' => 'Other import workspace',
            'is_default' => false,
        ]);

        WorkspaceImportAlias::withoutWorkspaceScope()->create([
            'workspace_id' => $otherWorkspace->id,
            'field_binding_id' => $sku->id,
            'alias_name' => 'Артикул поставщика',
            'source' => 'supplier-b',
        ]);

        $this->assertNull($this->workbench->suggestMappings(['Артикул поставщика'])[0]);

        WorkspaceImportAlias::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'field_binding_id' => $sku->id,
            'alias_name' => 'Артикул поставщика',
            'source' => 'supplier-a',
        ]);

        $this->assertSame((string) $sku->id, (string) $this->workbench->suggestMappings(['Артикул поставщика'])[0]);

        $name = FieldBinding::query()
            ->where('object_type', 'product')
            ->whereHas('fieldDefinition', fn ($query) => $query->where('code', 'name'))
            ->firstOrFail();
        $localizedName = $name->fieldDefinition->localizedLabel('uk');
        $this->assertSame((string) $name->id, (string) $this->workbench->suggestMappings([$localizedName])[0]);
    }

    public function test_verified_global_aliases_match_and_fuzzy_suggestions_are_not_applied(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        app(WorkspaceContext::class)->reset();

        $name = FieldBinding::query()
            ->where('object_type', 'product')
            ->whereHas('fieldDefinition', fn ($query) => $query->where('code', 'name'))
            ->firstOrFail();
        $sku = FieldBinding::query()
            ->where('object_type', 'product_variant')
            ->whereHas('fieldDefinition', fn ($query) => $query->where('code', 'sku'))
            ->firstOrFail();

        $mappings = $this->workbench->suggestMappings(['Наименование', 'Артикул', 'РРЦ']);
        $this->assertSame((string) $name->id, (string) $mappings[0]);
        $this->assertSame((string) $sku->id, (string) $mappings[1]);
        $this->assertSame(ProductImportWorkbench::PRICE_TARGET_ID, $mappings[2]);

        $fuzzyHeader = 'Наименоване';
        $automaticMappings = $this->workbench->suggestMappings([$fuzzyHeader]);
        $this->assertNull($automaticMappings[0], 'A one-character typo must not silently select a dictionary field.');

        $fuzzySuggestions = $this->workbench->suggestFuzzyMappings([$fuzzyHeader], $automaticMappings);
        $this->assertSame((string) $name->id, (string) $fuzzySuggestions[0]);
        $this->assertSame([], $this->workbench->suggestFuzzyMappings([$fuzzyHeader], [0 => $name->id]));
    }

    private function mapping(array $codes = [0 => 'sku', 1 => 'name', 2 => 'price', 3 => 'gtin']): array
    {
        $mapping = [];
        foreach ($codes as $column => $code) {
            $mapping[$column] = [
                'binding_id' => 'test-'.$code,
                'code' => $code,
                'label' => ucfirst($code),
                'data_type' => $code === 'price' ? 'decimal' : 'text',
                'required' => in_array($code, ['name', 'price'], true),
                'object_type' => 'product',
                'unit' => 'none',
            ];
        }

        return $mapping;
    }

    private function grantWorkspacePermission(Workspace $workspace, User $user, string $code): WorkspaceUser
    {
        $this->seed(WorkspaceRbacPermissionSeeder::class);

        $membership = WorkspaceUser::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $role = WorkspaceRole::query()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Product import editor '.Str::uuid(),
        ]);

        $permission = WorkspacePermission::query()->where('code', $code)->sole();

        DB::table('workspace_user_roles')->insert([
            'workspace_id' => $workspace->id,
            'workspace_user_id' => $membership->id,
            'workspace_role_id' => $role->id,
        ]);

        DB::table('workspace_role_permissions')->insert([
            'workspace_id' => $workspace->id,
            'workspace_role_id' => $role->id,
            'workspace_permission_id' => $permission->id,
        ]);

        return $membership;
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'product-import-poc-');
        $this->assertIsString($path);
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /** @param array<string, string> $entries */
    private function zipFile(array $entries): string
    {
        $path = $this->temporaryFile('');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
            $zip->setCompressionName($name, ZipArchive::CM_DEFLATE, 9);
        }
        $zip->close();

        return $path;
    }

    private function expectRuntimeErrorFor(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected an unsafe or unsupported input to be rejected.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
    }

    /** @return array<string, int|null> */
    public function test_width_mm_apply_values_respect_storage_units(): void
    {
        $mapping = [
            0 => ['binding_id' => 'fixture-sku', 'code' => 'sku', 'label' => 'SKU', 'data_type' => 'text', 'required' => false, 'object_type' => 'product_variant', 'unit' => 'none'],
            1 => ['binding_id' => 'fixture-name', 'code' => 'name', 'label' => 'Name', 'data_type' => 'text', 'required' => true, 'object_type' => 'product', 'unit' => 'none'],
            2 => ['binding_id' => 'fixture-width', 'code' => 'width_mm', 'label' => 'Width', 'data_type' => 'number', 'required' => false, 'object_type' => 'product', 'unit' => 'none'],
        ];
        $csv = "SKU;Name;Width, mm\r\nW-1;Chair;250\r\n";
        $path = $this->temporaryFile($csv);
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'width.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', '.', $mapping);
        $applier = app(ProductImportApplier::class);
        $plan = $applier->plan($this->user, $this->workspace, $started['id']);
        $this->assertSame(1, $plan->willCreate);

        $mapping[2]['unit'] = 'cm_to_mm';
        $csv2 = "SKU;Name;Width\r\nW-2;Table;25\r\n";
        $path2 = $this->temporaryFile($csv2);
        $started2 = $this->workbench->begin($this->user, $this->workspace, $path2, 'csv', 'width2.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started2['id'], 'CSV', 1, 'UTF-8', ';', '.', $mapping);
        $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $applier->dispatchApply(
            $this->user,
            $this->workspace,
            $started2['id'],
            (string) $this->workbench->sessionInfo($this->user, $this->workspace, $started2['id'])['mapping_structure_signature'],
            hash('sha256', $started2['id']."\0".$this->workbench->sessionInfo($this->user, $this->workspace, $started2['id'])['mapping_structure_signature']),
        );
        $product = Product::withoutWorkspaceScope()->where('sku', 'W-2')->firstOrFail();
        $this->assertSame(250, (int) $product->width_mm);

        $mapping[2]['unit'] = 'mm_to_cm';
        $csv3 = "SKU;Name;Width\r\nW-3;Desk;250\r\n";
        $path3 = $this->temporaryFile($csv3);
        $started3 = $this->workbench->begin($this->user, $this->workspace, $path3, 'csv', 'width3.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started3['id'], 'CSV', 1, 'UTF-8', ';', '.', $mapping);
        $row = $this->workbench->grid($this->user, $this->workspace, $started3['id'], [], '', false)['data'][0];
        $this->assertNotSame('', $row['_errors_text']);
        $this->assertStringContainsString('Width', $row['_errors_text']);
    }

    public function test_net_weight_g_to_kg_applies_in_kilograms(): void
    {
        $mapping = [
            0 => ['binding_id' => 'fixture-sku', 'code' => 'sku', 'label' => 'SKU', 'data_type' => 'text', 'required' => false, 'object_type' => 'product_variant', 'unit' => 'none'],
            1 => ['binding_id' => 'fixture-name', 'code' => 'name', 'label' => 'Name', 'data_type' => 'text', 'required' => true, 'object_type' => 'product', 'unit' => 'none'],
            2 => ['binding_id' => 'fixture-weight', 'code' => 'net_weight', 'label' => 'Net weight', 'data_type' => 'decimal', 'required' => false, 'object_type' => 'product', 'unit' => 'g_to_kg'],
        ];
        $csv = "SKU;Name;Weight\r\nG-1;Bag;1500\r\n";
        $path = $this->temporaryFile($csv);
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'weight.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', '.', $mapping);
        $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $applier = app(ProductImportApplier::class);
        $signature = (string) $this->workbench->sessionInfo($this->user, $this->workspace, $started['id'])['mapping_structure_signature'];
        $applier->dispatchApply($this->user, $this->workspace, $started['id'], $signature, hash('sha256', $started['id']."\0".$signature));
        $product = Product::withoutWorkspaceScope()->where('sku', 'G-1')->firstOrFail();
        $this->assertEqualsWithDelta(1.5, (float) $product->net_weight, 0.0001);
    }

    public function test_boolean_dynamic_field_preview_and_apply(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $binding = FieldBinding::query()
            ->whereHas('fieldDefinition', fn ($query) => $query->where('code', 'shipping_required'))
            ->where('object_type', 'product_variant')
            ->firstOrFail();
        $mapping = [
            0 => ['binding_id' => (string) $binding->id, 'code' => 'shipping_required', 'label' => 'Ship', 'data_type' => 'boolean', 'required' => false, 'object_type' => 'product_variant', 'unit' => 'none'],
            1 => ['binding_id' => 'fixture-sku', 'code' => 'sku', 'label' => 'SKU', 'data_type' => 'text', 'required' => false, 'object_type' => 'product_variant', 'unit' => 'none'],
            2 => ['binding_id' => 'fixture-name', 'code' => 'name', 'label' => 'Name', 'data_type' => 'text', 'required' => true, 'object_type' => 'product', 'unit' => 'none'],
        ];
        $csv = "Ship;SKU;Name\r\nтак;BOOL-1;Bool product\r\nmaybe;BOOL-2;Bad\r\n";
        $path = $this->temporaryFile($csv);
        $started = $this->workbench->begin($this->user, $this->workspace, $path, 'csv', 'bool.csv');
        $this->workbench->buildDraft($this->user, $this->workspace, $started['id'], 'CSV', 1, 'UTF-8', ';', '.', $mapping);
        $rows = $this->workbench->grid($this->user, $this->workspace, $started['id'], [], '', false)['data'];
        $this->assertSame('', $rows[0]['_errors_text']);
        $this->assertNotSame('', $rows[1]['_errors_text']);

        $this->grantWorkspacePermission($this->workspace, $this->user, WorkspacePermissions::MANAGE_PRODUCTS);
        $signature = (string) $this->workbench->sessionInfo($this->user, $this->workspace, $started['id'])['mapping_structure_signature'];
        app(ProductImportApplier::class)->dispatchApply(
            $this->user,
            $this->workspace,
            $started['id'],
            $signature,
            hash('sha256', $started['id']."\0".$signature),
        );
        $product = Product::withoutWorkspaceScope()->where('sku', 'BOOL-1')->firstOrFail();
        $variant = ProductVariant::withoutWorkspaceScope()->where('product_id', $product->id)->firstOrFail();
        $stored = VariantFieldValue::withoutWorkspaceScope()
            ->where('field_binding_id', $binding->id)
            ->where('variant_id', $variant->id)
            ->first();
        $this->assertNotNull($stored);
        $this->assertSame('1.000000', (string) $stored->value_num);
        $this->assertNull(Product::withoutWorkspaceScope()->where('sku', 'BOOL-2')->first());
    }

    private function catalogSnapshot(): array
    {
        $tables = [
            'products',
            'product_variants',
            'product_field_values',
            'variant_field_values',
            'prices',
            'price_lists',
            'price_list_items',
            'stocks',
            'inventory_locations',
            'inventory_records',
            'product_prices',
            'product_stocks',
        ];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = Schema::hasTable($table) ? DB::table($table)->count() : null;
        }

        return $counts;
    }
}
