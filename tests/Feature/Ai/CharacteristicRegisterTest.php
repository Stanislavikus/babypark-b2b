<?php

namespace Tests\Feature\Ai;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\CharacteristicState;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Filament\Pages\Ai\ManageCharacteristics;
use App\Jobs\Ai\ResearchCharacteristicsJob;
use App\Models\AttributeGroup;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\DataSource;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\Product;
use App\Models\ProductCharacteristic;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\SourceRecord;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Services\Ai\Attributes\AttributeConsensus;
use App\Services\Ai\Attributes\AttributeFields;
use App\Services\Ai\Attributes\AttributeFinding;
use App\Services\Ai\Attributes\AttributeReport;
use App\Services\Ai\Attributes\AttributeSubject;
use App\Services\Ai\Attributes\CharacteristicRegister;
use App\Services\Ai\Attributes\EvidenceLevel;
use App\Services\Ai\Attributes\FeatureMemory;
use App\Services\Ai\Attributes\MissingCharacteristicsFile;
use App\Services\Ai\Attributes\ProofRules;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\ProductImport\ProductImportApplier;
use App\Services\ProductImport\ProductImportApplyContext;
use App\Services\ProductImport\ProductImportApplyEngine;
use App\Services\ProductImport\ProductImportWorkbench;
use App\Services\ProductStructure\ProductCompletenessService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\CanonicalActiveFieldSeeder;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithFieldMappingFixtures;

/** A tool shop on purpose: nothing here may depend on the trade of the first client. */
final class CharacteristicRegisterTest extends AiTestCase
{
    use InteractsWithFieldMappingFixtures;

    private User $actor;

    private ProductType $type;

    private ProductTypeGroupPlacement $group;

    private Product $drill;

    /** @var array<string, FieldBinding> */
    private array $bindings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS, WorkspacePermissions::MANAGE_PRODUCTS]);
        $ids = ['workspace_id' => $this->workspace->id];
        $this->type = ProductType::query()->create([...$ids, 'code' => 'drills', 'localized_labels' => ['uk' => 'Дрилі'], 'status' => 'active', 'is_default' => false, 'structure_revision' => 1]);
        $this->group = ProductTypeGroupPlacement::query()->create([...$ids, 'product_type_id' => $this->type->id, 'sort_order' => 1, 'is_optional' => false, 'default_active' => true,
            'attribute_group_id' => AttributeGroup::query()->create([...$ids, 'code' => 'drill_data', 'localized_labels' => ['uk' => 'Характеристики'], 'status' => 'active'])->id]);
        $this->field('chuck', AttributeDataType::Select, true, ['validation_rules' => ['options' => [['code' => '7', 'labels' => ['uk' => 'Швидкозатискний']], ['code' => '8', 'labels' => ['uk' => 'Ключовий']]]]]);
        $this->field('mass', AttributeDataType::Decimal, true, ['unit' => 'kg']);
        $this->field('case', AttributeDataType::Text, false);
        DataSource::query()->create([...$ids, 'code' => 'erp', 'type' => 'odoo', 'name' => 'ERP', 'is_active' => true]);
        $this->drill = $this->product('Дриль Bosch X1');
    }

    private function field(string $code, AttributeDataType $type, bool $required, array $more = []): void
    {
        $ids = ['workspace_id' => $this->workspace->id];
        $definition = FieldDefinition::query()->create([...$ids, 'code' => $code, 'data_type' => $type, 'scope' => AttributeScope::WorkspaceCustom, 'localized_labels' => ['uk' => $code],
            'is_localizable' => false, 'is_multi_value' => false, 'status' => AttributeStatus::Active, ...$more]);
        $this->bindings[$code] = FieldBinding::query()->create([...$ids, 'object_type' => FieldObjectType::Product, 'storage_type' => AttributeStorageType::Dynamic, 'field_group' => 'characteristics', 'is_required' => false,
            'is_filterable' => true, 'is_sortable' => false, 'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []], 'sort_order' => 1, 'status' => AttributeStatus::Active, 'field_definition_id' => $definition->id]);
        ProductTypeFieldPlacement::query()->create([...$ids, 'product_type_id' => $this->type->id, 'product_type_group_placement_id' => $this->group->id, 'sort_order' => count($this->bindings), 'required_for_completeness' => $required, 'field_binding_id' => $this->bindings[$code]->id]);
    }

    private function product(string $name, ?ProductType $type = null): Product
    {
        $product = Product::query()->create(['workspace_id' => $this->workspace->id, 'sku' => fake()->unique()->bothify('T-#####'), 'name' => $name, 'is_active' => true, 'data_source_id' => DataSource::query()->value('id')]);
        Product::query()->whereKey($product->id)->update(['product_type_id' => ($type ?? $this->type)->id]);

        return $product->refresh();
    }

    /** @param array<string, array{string, string|null, string}> $found code => status, value, words of the page */
    private function found(array $found, ?Product $product = null, ?string $stopped = null): void
    {
        $findings = [];
        foreach ($found as $code => [$status, $value, $shown]) {
            $findings[$code] = new AttributeFinding($code, $status, $status === AttributeFinding::CONFIRMED ? $value : null, $value === null ? [] : [[
                'value' => $value, 'shown' => $shown, 'sites' => ['a.example'], 'maker' => false, 'extract' => false, 'sources' => [['url' => 'https://a.example/x1', 'quote' => $shown, 'proof' => 'verified', 'maker' => false]],
            ]], chosen: $value, level: $value === null ? EvidenceLevel::None : EvidenceLevel::TwoSites);
        }
        $this->register()->save($this->workspace, ($product ?? $this->drill)->id, new AttributeReport(new AttributeSubject('X1'), 'm', $findings, [], [], '0', $stopped, provenBy: array_map(ProofRules::of(...), array_column(app(AttributeFields::class)->of($this->type), null, 'code'))));
    }

    private function register(): CharacteristicRegister
    {
        return app(CharacteristicRegister::class);
    }

    private function value(string $code, ?Product $product = null): ?string
    {
        $slot = ProductFieldValue::query()->where('product_id', ($product ?? $this->drill)->id)->where('field_binding_id', $this->bindings[$code]->id)->first();

        return $slot === null ? null : ($slot->value_text ?? (string) (float) $slot->value_num);
    }

    #[Test]
    public function only_proven_values_go_into_empty_fields_and_can_be_taken_back(): void
    {
        ProductFieldValue::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $this->drill->id, 'field_binding_id' => $this->bindings['mass']->id, 'value_num' => '1.5']);
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний'], 'mass' => ['confirmed', '1.8', '1.8'], 'case' => ['single', 'сталевий кейс', 'Сталевий кейс']]);

        $state = $this->register()->read($this->workspace);
        $this->assertSame(['chuck'], array_column($state['proposals'], 'code'));
        // A number that differs from the card and a value of one site are for a person.
        $this->assertSame(['mass', 'case'], array_keys($state['questions']));
        $this->assertSame(0, $state['ready']);

        $this->assertSame(1, $this->register()->write($this->actor, $this->workspace));
        $this->assertSame(['7', '1.5', null], [$this->value('chuck'), $this->value('mass'), $this->value('case')]);

        $row = $this->register()->read($this->workspace)['changes'][0];
        $this->assertSame([null, 'Швидкозатискний'], [$row['before'], $row['after']]);
        $this->assertTrue($this->register()->undo($this->actor, $this->workspace, $row['row']));
        $this->assertNull($this->value('chuck'));
        $this->assertCount(1, $this->register()->read($this->workspace)['proposals']);
    }

    #[Test]
    public function only_checked_pages_teach_when_one_site_is_enough(): void
    {
        foreach (['verified' => ['chuck' => ['Швидкозатискний' => 1.0]], 'unread' => []] as $proof => $right) {
            foreach (range(1, 7) as $number) {
                $sources = array_map(static fn (string $site): array => ['url' => "https://{$site}.example/x{$number}", 'quote' => 'q', 'proof' => $site === 'a' ? 'verified' : $proof, 'maker' => false], ['b', 'c', 'a']);
                $finding = new AttributeFinding('chuck', AttributeFinding::CONFIRMED, '7', [['value' => '7', 'shown' => 'Швидкозатискний', 'sites' => ['a.example'], 'maker' => false, 'extract' => false, 'sources' => $sources]], chosen: '7', level: EvidenceLevel::TwoSites);
                $this->register()->save($this->workspace, $this->product("Drill {$proof} {$number}")->id, new AttributeReport(new AttributeSubject('X1'), 'm', ['chuck' => $finding], [], [], '0', null));
            }
            $single = (new FeatureMemory)->single((string) $this->workspace->id);
            $this->assertSame($right, $single, $proof);
            ProductCharacteristic::query()->delete();
        }
    }

    #[Test]
    public function a_product_is_ready_only_when_every_value_has_a_known_source(): void
    {
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний'], 'case' => ['confirmed', 'сталевий кейс', 'Сталевий кейс']]);
        ProductFieldValue::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $this->drill->id, 'field_binding_id' => $this->bindings['mass']->id, 'value_num' => '1.500000']);
        $this->register()->write($this->actor, $this->workspace);
        $this->assertSame('Сталевий кейс', $this->value('case'));

        $state = $this->register()->read($this->workspace);
        $this->assertSame([0, 1], [$state['ready'], $state['unsourced']]);

        // The number of the card is right, a person says.
        $this->register()->decide($this->actor, $this->workspace, $this->drill->id, 'mass', '1,5');
        $state = $this->register()->read($this->workspace);
        $this->assertSame([1, 0], [$state['ready'], $state['unsourced']]);
        // Ready, but not without a person. Nothing was found to compare the answer with.
        $this->assertSame([0, 2, 2, 0], [$state['automatic'], $state['required_done'], $state['required'], $state['judged']]);
    }

    #[Test]
    public function what_only_the_shop_knows_is_no_gap_of_a_card(): void
    {
        $this->register()->save($this->workspace, $this->drill->id, new AttributeReport(new AttributeSubject('X1'), 'm', [], [], [], '0', ofTheShop: ['case']));

        $this->assertSame([2, 0], array_values(array_intersect_key($this->register()->read($this->workspace)['products'][0], ['required' => 0, 'other' => 0])));
    }

    #[Test]
    public function the_answers_of_people_measure_how_often_the_search_was_right(): void
    {
        $second = $this->product('Дриль Bosch X2');
        $this->found(['chuck' => ['conflict', '7', 'Швидкозатискний']]);
        $this->found(['chuck' => ['conflict', '7', 'Швидкозатискний']], $second);
        $this->register()->decide($this->actor, $this->workspace, $this->drill->id, 'chuck', '7');
        $this->register()->decide($this->actor, $this->workspace, $second->id, 'chuck', '8');

        $state = $this->register()->read($this->workspace);

        $this->assertSame([2, 1], [$state['judged'], $state['agreed']]);
        Livewire::actingAs($this->actor)->test(ManageCharacteristics::class)->assertSee(__('characteristics_page.measures.right', ['count' => 1, 'total' => 2, 'percent' => '50']));
    }

    #[Test]
    public function an_answer_is_compared_with_what_was_offered_and_an_exemption_is_work_of_a_person(): void
    {
        $candidate = static fn (string $value, string $shown): array => ['value' => $value, 'shown' => $shown, 'sites' => ['a.example'], 'maker' => false, 'extract' => false, 'sources' => [['url' => 'https://a.example/x1', 'quote' => $shown, 'proof' => 'verified', 'maker' => false]]];
        $chuck = new AttributeFinding('chuck', AttributeFinding::CONFLICT, null, [$candidate('7', 'Швидкозатискний'), $candidate('8', 'Ключовий')], chosen: '8');
        $this->register()->save($this->workspace, $this->drill->id, new AttributeReport(new AttributeSubject('X1'), 'm', ['chuck' => $chuck], [], [], '0'));
        $this->register()->decide($this->actor, $this->workspace, $this->drill->id, 'chuck', '8');
        $state = $this->register()->read($this->workspace);
        $this->assertSame([1, 1], [$state['judged'], $state['agreed']]);

        $second = $this->product('Дриль Bosch X2');
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний'], 'case' => ['confirmed', 'кейс', 'Кейс']], $second);
        $this->register()->write($this->actor, $this->workspace);
        $this->register()->exempt($this->actor, $this->workspace, $second->id, 'mass');
        $state = $this->register()->read($this->workspace);
        $this->assertSame([1, 0], [$state['ready'], $state['automatic']]);
    }

    #[Test]
    public function an_offered_value_is_accepted_with_one_click(): void
    {
        $this->found(['chuck' => ['conflict', '7', 'Швидкозатискний']]);

        Livewire::actingAs($this->actor)->test(ManageCharacteristics::class)->set('tab', 'questions')
            ->assertSee(__('characteristics_page.accept', ['value' => 'Швидкозатискний']))->call('decide', $this->drill->id, 'chuck', '7');

        $this->assertSame('7', $this->value('chuck'));
    }

    #[Test]
    public function a_file_fills_empty_characteristics_of_products_that_are_there(): void
    {
        Product::query()->whereKey($this->drill->id)->update(['barcode_ean' => '0088381682121']);
        $this->bindings['chuck']->fieldDefinition->update(['validation_rules' => ['options' => [['code' => '7', 'labels' => ['uk' => 'Швидкозатискний', 'en' => 'Keyless']], ['code' => '8', 'labels' => ['uk' => 'Ключовий']]]]]);
        $saw = $this->product('Дриль Bosch X2');
        $this->found(['mass' => ['confirmed', '1.9', '1.9']], $saw);
        $this->register()->write($this->actor, $this->workspace);
        $mapping = array_map(fn (string $code): array => ['code' => $code, 'binding_id' => $this->bindings[$code]->id ?? null, 'is_ours' => $code === 'sku'], ['sku', 'gtin', 'name', 'chuck', 'mass']);
        $row = static fn (int $line, array $fields): array => ['source_row' => $line, 'error_count' => 0, 'fields' => $fields];
        // By the barcode without its zeros and an article of the supplier, then by our article; the third product is new.
        $rows = [
            $row(2, ['sku' => 'SUP-1', 'gtin' => '88381682121', 'name' => 'Drill', 'chuck' => 'keyless', 'mass' => '1.8']),
            $row(3, ['sku' => $saw->sku, 'name' => 'Drill 2', 'chuck' => 'Магнітний', 'mass' => '2.4']),
            $row(4, ['sku' => 'SUP-3', 'gtin' => '4006381333931', 'name' => 'Drill 3', 'mass' => '2', 'chuck' => 'Ключовий']),
            $row(5, ['sku' => $saw->sku, 'gtin' => '88381682121', 'name' => 'Two products', 'mass' => '3']),
        ];
        $engine = app(ProductImportApplyEngine::class);
        $context = new ProductImportApplyContext($this->workspace, $mapping);
        $plan = $engine->plan($context, $rows);
        $this->assertSame([1, 2, 0], [$plan->willCreate, $plan->willFill, $plan->skipSkuExists]);

        $seen = [];
        $done = array_map(fn (array $one): object => $engine->applySingleRow($this->workspace, $context, $one, $seen, $this->actor, 'maker.xlsx'), $rows);
        $this->assertSame(['filled', 'skipped', 'created', 'skipped'], array_column(array_map(get_object_vars(...), $done), 'result'));
        $this->assertSame(['7', '1.8', '1.9', null], [$this->value('chuck'), $this->value('mass'), $this->value('mass', $saw), $this->value('chuck', $saw)]);
        $this->assertStringContainsString('chuck', $done[1]->reason);
        $this->assertStringContainsString('mass', $done[1]->reason);
        $this->assertSame(__('product_import.apply.reason.several'), $done[3]->reason);

        $this->assertSame('8', $this->value('chuck', Product::query()->where('sku', 'SUP-3')->sole()));

        // The source is known, a search does not touch it, and a person takes it back.
        $row = ProductCharacteristic::query()->where('product_id', $this->drill->id)->where('value', '7')->sole();
        $this->assertSame('maker.xlsx, 2', $row->candidates[0]['sources'][0]['file']);
        $this->found(['chuck' => ['confirmed', '8', 'Ключовий']]);
        $this->assertSame('7', $row->refresh()->value);
        $this->assertTrue($this->register()->undo($this->actor, $this->workspace, $row->id));
        $this->assertNull($this->value('chuck'));
        Livewire::actingAs($this->actor)->test(ManageCharacteristics::class)->set('tab', 'questions')->assertOk();
    }

    #[Test]
    public function what_is_missing_goes_to_a_supplier_and_comes_back_in_the_same_file(): void
    {
        Product::query()->whereKey($this->drill->id)->update(['barcode_ean' => '0088381682121']);
        $this->seed(FieldDefinitionSeeder::class);
        $products = $this->register()->read($this->workspace)['products'];
        $type = array_key_first(MissingCharacteristicsFile::types($products));
        $rows = MissingCharacteristicsFile::rows($products, $type);
        $column = array_find_key($rows[0], static fn (string $heading): bool => str_starts_with($heading, 'mass, '));
        $this->assertIsInt($column);
        $this->assertSame(['0088381682121', ''], [$rows[1][1], $rows[1][$column]]);

        $path = tempnam(sys_get_temp_dir(), 'missing').'.xlsx';
        $rows[1][$column] = '1,8 кг';
        MissingCharacteristicsFile::write($rows, $path);
        Storage::fake('local');
        $workbench = app(ProductImportWorkbench::class);
        $session = $workbench->begin($this->actor, $this->workspace, $path, 'xlsx', 'back.xlsx');
        $preview = $workbench->preview($this->actor, $this->workspace, $session['id'], $session['sheets'][0], 1, 'UTF-8', ',');
        $this->assertSame($rows[0], $preview['headers']);
        $this->assertSame('0088381682121', $preview['sample'][0][1] ?? $preview['sample'][0]['values'][1] ?? null);
        $targets = $workbench->suggestMappings($preview['headers']);
        $this->assertSame($this->bindings['mass']->id, $targets[$column]);
        $this->assertTrue($workbench->hasOwnArticles($preview['headers']));
        $this->assertCount(4, array_filter([$targets[0] ?? null, $targets[1] ?? null, $targets[2] ?? null, $targets[3] ?? null]));

        Livewire::actingAs($this->actor)->test(ManageCharacteristics::class)->callAction('missingFile', ['type' => $type])->assertHasNoActionErrors()->assertFileDownloaded();
        unlink($path);
    }

    #[Test]
    public function a_file_of_a_supplier_with_packed_characteristics_goes_the_whole_way(): void
    {
        Storage::fake('local');
        $this->seed(FieldDefinitionSeeder::class);
        Product::query()->whereKey($this->drill->id)->update(['barcode_ean' => '4006381333931']);
        $path = tempnam(sys_get_temp_dir(), 'supplier').'.csv';
        file_put_contents($path, "sku,gtin,name,Характеристики\nS-1,4006381333931,Drill,chuck: Ключовий; mass: 1800 г\nS-2,,New,mass: 2 кг; case: кейс\n");
        $workbench = app(ProductImportWorkbench::class);
        $id = $workbench->begin($this->actor, $this->workspace, $path, 'csv', 'supplier.csv')['id'];
        $preview = $workbench->preview($this->actor, $this->workspace, $id, 'CSV', 1, 'UTF-8', ',');
        $this->assertSame(['sku', 'gtin', 'name', 'Характеристики', 'chuck', 'mass', 'case'], $preview['headers']);
        $targets = $workbench->suggestMappings($preview['headers']);
        $this->assertSame([$this->bindings['chuck']->id, $this->bindings['mass']->id], [$targets[4], $targets[5]]);

        $mapping = [];
        foreach ([0 => 'sku', 1 => 'gtin', 2 => 'name', 4 => 'chuck', 5 => 'mass'] as $column => $code) {
            $definition = FieldDefinition::query()->where('code', $code)->sole();
            $mapping[$column] = ['binding_id' => $targets[$column], 'code' => $code, 'label' => $code, 'data_type' => $definition->data_type->value, 'object_type' => 'product', 'required' => false, 'unit' => 'none', 'measure' => $definition->measureUnit()];
        }
        $workbench->buildDraft($this->actor, $this->workspace, $id, 'CSV', 1, 'UTF-8', ',', '.', $mapping);
        $workbench->writeSessionMeta($this->actor, $this->workspace, $id, ['apply_status' => 'running']);
        app(ProductImportApplier::class)->runApply($this->actor, $this->workspace, $id);

        $progress = app(ProductImportApplier::class)->applyStatus($this->actor, $this->workspace, $id)['progress'];
        $this->assertSame([1, 1, 0], [$progress['created'], $progress['filled'], $progress['skipped']]);
        $this->assertSame(['8', '1.8'], [$this->value('chuck'), $this->value('mass')]);
        unlink($path);
    }

    /**
     * @param  list<list<string>>  $table
     * @param  (callable(): void)|null  $meanwhile  what happens between the check and the writing
     * @return array<string, mixed> what was done; `plan` is what was shown before
     */
    private function upload(array $table, bool $isOurs = false, ?callable $meanwhile = null, ?bool $createsNew = null): array
    {
        Storage::fake('local');
        if (FieldDefinition::query()->where('code', 'sku')->doesntExist()) {
            $this->seed(FieldDefinitionSeeder::class);
        }
        $path = tempnam(sys_get_temp_dir(), 'claims').'.xlsx';
        MissingCharacteristicsFile::write($table, $path);
        $workbench = app(ProductImportWorkbench::class);
        $session = $workbench->begin($this->actor, $this->workspace, $path, 'xlsx', 'maker.xlsx');
        unlink($path);
        [$id, $sheet] = [$session['id'], $session['sheets'][0]];
        $headers = $workbench->preview($this->actor, $this->workspace, $id, $sheet, 1, 'UTF-8', ',')['headers'];
        $mapping = [];
        foreach (array_filter($workbench->suggestMappings($headers)) as $column => $target) {
            $definition = FieldBinding::query()->with('fieldDefinition')->findOrFail($target)->fieldDefinition;
            $mapping[$column] = ['binding_id' => $target, 'code' => $definition->code, 'label' => $definition->code, 'data_type' => $definition->data_type->value, 'object_type' => 'product', 'required' => false, 'unit' => 'none', 'measure' => $definition->measureUnit(), 'is_ours' => $isOurs];
        }
        $workbench->buildDraft($this->actor, $this->workspace, $id, $sheet, 1, 'UTF-8', ',', '.', $mapping);
        $applier = app(ProductImportApplier::class);
        $plan = $applier->plan($this->actor, $this->workspace, $id);
        $meanwhile === null || $meanwhile();
        $workbench->writeSessionMeta($this->actor, $this->workspace, $id, ['apply_status' => 'running', 'create_new' => $createsNew]);
        $applier->runApply($this->actor, $this->workspace, $id);

        return [...$applier->applyStatus($this->actor, $this->workspace, $id)['progress'], 'plan' => $plan, 'report' => $applier->applyReportCsv($this->actor, $this->workspace, $id)];
    }

    #[Test]
    public function the_plan_tells_what_will_really_happen_to_known_values_and_products_without_a_set(): void
    {
        $other = $this->product('Дриль без набору', ProductType::query()->create(['workspace_id' => $this->workspace->id, 'code' => 'bare', 'localized_labels' => ['uk' => 'Інше'], 'status' => 'active', 'is_default' => false, 'structure_revision' => 1]));
        $this->drill->update(['barcode_ean' => '4006381333931']);
        $other->update(['barcode_ean' => '4016428014969']);
        $file = [['sku', 'gtin', 'name', 'mass'], ['A', '4006381333931', 'Drill', '1.8 kg'], ['B', '4016428014969', 'Drill', '2 kg']];
        $done = $this->upload($file);
        $this->assertSame([1, 1, 1], [$done['plan']->willFill, $done['plan']->foreign, $done['filled']]);
        $this->assertStringContainsString(__('product_import.apply.fill.foreign', ['fields' => 'mass']), $done['report']);
        $this->assertNull($this->value('mass', $other));
        $again = $this->upload($file);
        $this->assertSame([0, false, 0], [$again['plan']->willFill, $again['plan']->canApply(), $again['filled']]);
    }

    #[Test]
    public function rows_that_disagree_fill_nothing_in_any_order_and_the_other_characteristics_go_on(): void
    {
        $this->drill->update(['barcode_ean' => '4006381333931']);
        $rows = [['A', '4006381333931', 'Drill', '1800', 'Ключовий'], ['B', '4006381333931', 'Drill', '2300', 'ключовий']];
        foreach ([$rows, array_reverse($rows)] as $order) {
            $done = $this->upload([['sku', 'gtin', 'name', 'mass, g', 'chuck'], ...$order]);
            $this->assertSame([null, '8', 1, 0, 1], [$this->value('mass'), $this->value('chuck'), $done['plan']->willFill, $done['created'], $done['plan']->heldValues]);
            $this->assertStringContainsString('2, 3', $done['report']);
            $this->register()->undo($this->actor, $this->workspace, ProductCharacteristic::query()->whereNotNull('written')->sole()->id);
            ProductCharacteristic::query()->delete();
        }

        // The same weight in two units is one value.
        $this->upload([['sku', 'gtin', 'name', 'mass'], ['A', '4006381333931', 'Drill', '1.8 kg'], ['B', '4006381333931', 'Drill', '1800 г']]);
        $this->assertSame('1.8', $this->value('mass'));
    }

    #[Test]
    public function a_row_finds_its_product_only_when_there_is_no_doubt(): void
    {
        $ours = $this->drill->sku;
        $this->drill->update(['barcode_ean' => '4006381333931']);
        $other = $this->product('Дриль Bosch X2');
        $other->update(['barcode_ean' => '4007923148549']);
        $head = ['sku', 'gtin', 'name', 'mass'];
        foreach ([
            'article_only' => [[$ours, '', 'Drill', '1.8 kg'], false],
            'several' => [[$ours, '4007923148549', 'Drill', '1.8 kg'], true],
            'other_barcode' => [[$ours, '4016428014969', 'Drill', '1.8 kg'], true],
            'bad_barcode' => [['EXT', '4006381333932', 'Drill', '1.8 kg'], false],
        ] as $reason => [$row, $isOurs]) {
            $done = $this->upload([$head, $row], $isOurs, createsNew: true);
            $this->assertSame([null, null, 0, 1], [$this->value('mass'), $this->value('mass', $other), $done['created'], $done['plan']->skipUncertain], $reason);
            $this->assertStringContainsString(mb_substr(__('product_import.apply.reason.'.$reason), 0, 20), $done['report']);
        }
        $this->upload([$head, [$ours, '', 'Drill', '1.8 kg']], true);
        $this->assertSame('1.8', $this->value('mass'));
    }

    #[Test]
    public function safety_and_a_contradiction_are_questions_and_a_zero_is_no_weight(): void
    {
        $this->drill->update(['barcode_ean' => '4006381333931']);
        $head = ['sku', 'gtin', 'name', 'mass'];
        $this->found(['mass' => ['doubtful', '11.17', '11.17 kg']]);
        $done = $this->upload([$head, ['A', '4006381333931', 'Drill', '10.6 kg']]);
        $this->assertSame([null, 0, 1], [$this->value('mass'), $done['filled'], $done['asked']]);
        $this->assertSame(0, $this->upload([$head, ['A', '4006381333931', 'Drill', '10.6 kg']])['asked']);
        $question = $this->register()->read($this->workspace)['questions']['mass']['rows'][0];
        $this->assertEqualsCanonicalizing(['10.6', '11.17'], array_column($question['candidates'], 'value'));
        Livewire::actingAs($this->actor)->test(ManageCharacteristics::class)->set('tab', 'questions')->assertSee('maker.xlsx, 2')->assertSee('11.17');

        // A search that comes later does not lose what the file said, and its proof is not enough against it.
        $this->found(['mass' => ['confirmed', '11.17', '11.17 kg']]);
        $this->assertSame(0, $this->register()->write($this->actor, $this->workspace));
        $this->register()->decide($this->actor, $this->workspace, $this->drill->id, 'mass', '11.17');
        $this->assertSame('11.17', $this->value('mass'));

        $second = $this->product('Дриль Bosch X2');
        $second->update(['barcode_ean' => '4007923148549']);
        $this->assertSame(1, $this->upload([$head, ['B', '4007923148549', 'Drill', '0 kg']])['asked']);
        $this->bindings['mass']->fieldDefinition->update(['is_safety' => true]);
        $third = $this->product('Дриль Bosch X3');
        $third->update(['barcode_ean' => '4016428014969']);
        $done = $this->upload([$head, ['C', '4016428014969', 'Drill', '1.8 kg']]);
        $this->assertSame([1, 0, 1], [$done['plan']->questions, $done['plan']->willFill, $done['asked']]);
        $this->assertNull($this->value('mass', $third));
    }

    #[Test]
    public function what_changed_after_the_check_is_not_written(): void
    {
        $head = ['sku', 'gtin', 'name', 'mass'];
        $row = ['A', '4006381333931', 'Drill', '1800 g'];
        $drill = fn (array $change): callable => function () use ($change): void {
            $this->drill->refresh()->update($change);
        };
        $field = fn (array $change): callable => function () use ($change): void {
            $this->bindings['mass']->fieldDefinition->refresh()->update($change);
        };
        foreach ([$drill(['barcode_ean' => '4016428014969']), $drill(['sku' => 'NEW-1']), $field(['unit' => 'g']), $field(['is_safety' => true])] as $change) {
            $this->drill->refresh()->update(['barcode_ean' => '4006381333931']);
            $this->bindings['mass']->fieldDefinition->refresh()->update(['unit' => 'kg', 'is_safety' => false]);
            $done = $this->upload([$head, $row], meanwhile: $change);
            $this->assertSame([null, 0, 0], [$this->value('mass'), $done['filled'], $done['created']]);
        }
    }

    #[Test]
    public function a_file_about_known_products_makes_no_drafts_until_a_person_says_so(): void
    {
        $this->drill->update(['barcode_ean' => '4006381333931']);
        $table = [['sku', 'gtin', 'name', 'mass'], ['A', '4006381333931', 'Drill', '1.8 kg'], ['', '', '', ''], ['N-1', '4016428014969', 'New drill', '2 kg']];
        $count = Product::query()->count();
        $done = $this->upload($table);
        $this->assertSame([1, 1, 0], [$done['plan']->willCreate, $done['filled'], $done['created']]);
        $this->assertSame($count, Product::query()->count());
        // The number of the row is the one a person sees in the file, empty rows included.
        $this->assertStringContainsString("\n4,N-1", $done['report']);

        $this->assertSame(1, $this->upload($table, createsNew: true)['created']);
        // A file with new products only is what the import was made for.
        $this->assertSame(1, $this->upload([$table[0], ['N-2', '', 'Newer drill', '2 kg']])['created']);
    }

    #[Test]
    public function a_proof_of_older_rules_or_settings_is_offered_and_not_written(): void
    {
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний'], 'mass' => ['confirmed', '1.8', '1.8']]);
        $shown = $this->register()->read($this->workspace)['proposals'];
        ProductCharacteristic::query()->where('value', '7')->update(['proven_by' => null]);
        $this->bindings['mass']->fieldDefinition->update(['is_safety' => true]);

        $state = $this->register()->read($this->workspace);
        $this->assertSame([2, 0, ['chuck', 'mass']], [count($shown), count($state['proposals']), collect($state['questions'])->keys()->sort()->values()->all()]);
        $this->assertSame(0, $this->register()->write($this->actor, $this->workspace));
        $this->assertNull($this->value('mass'));

        // A person still takes the offered value, and a new search proves it again.
        $this->register()->decide($this->actor, $this->workspace, $this->drill->id, 'chuck', '7');
        $this->found(['mass' => ['confirmed', '1.8', '1.8']]);
        $this->assertSame(1, $this->register()->write($this->actor, $this->workspace));
        $this->assertSame(['7', '1.8'], [$this->value('chuck'), $this->value('mass')]);
    }

    #[Test]
    public function a_question_shows_what_else_a_source_has_measured(): void
    {
        $source = static fn (string $proof, string $quote): array => ['url' => 'https://a.example/x1', 'quote' => $quote, 'proof' => $proof, 'maker' => false];
        $finding = new AttributeFinding('mass', AttributeFinding::SINGLE, null, [['value' => '1.8', 'shown' => '1.8', 'sites' => ['a.example', 'b.example'], 'maker' => false, 'extract' => false,
            'sources' => [$source('verified', 'mass of the drill 1.8 kg'), $source(AttributeConsensus::UNNAMED, 'with the case 1.8 kg')]]], chosen: '1.8', level: EvidenceLevel::OneSite);
        $this->register()->save($this->workspace, $this->drill->id, new AttributeReport(new AttributeSubject('X1'), 'm', ['mass' => $finding], [], [], '0', null));

        Livewire::actingAs($this->actor)->test(ManageCharacteristics::class)->set('tab', 'questions')
            ->assertSee(__('characteristics_page.other_part', ['quote' => 'with the case 1.8 kg']))
            ->assertDontSee(__('characteristics_page.other_part', ['quote' => 'mass of the drill 1.8 kg']));
    }

    #[Test]
    public function what_a_person_said_is_not_changed_by_a_search_and_a_stopped_search_erases_nothing(): void
    {
        $this->found(['chuck' => ['conflict', '7', 'Швидкозатискний'], 'mass' => ['confirmed', '1.8', '1.8']]);
        $this->register()->decide($this->actor, $this->workspace, $this->drill->id, 'chuck', '8');
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний'], 'mass' => ['missing', null, '']], stopped: 'no_money');

        $rows = ProductCharacteristic::query()->get()->keyBy('field_definition_id');
        $this->assertSame(['8', '8'], [$this->value('chuck'), $rows[$this->bindings['chuck']->field_definition_id]->value]);
        $this->assertSame(CharacteristicState::Proven, $rows[$this->bindings['mass']->field_definition_id]->state);

        $this->expectException(ValidationException::class);
        $this->register()->decide($this->actor, $this->workspace, $this->drill->id, 'mass', 'важкий');
    }

    #[Test]
    public function a_value_of_another_model_is_not_written_into_the_card(): void
    {
        $report = fn (Product $product): AttributeReport => new AttributeReport(AttributeSubject::ofProduct($product), 'm', ['mass' => new AttributeFinding('mass', AttributeFinding::CONFIRMED, '1.8', [], chosen: '1.8', level: EvidenceLevel::TwoSites)], [], [], '0',
            provenBy: array_map(ProofRules::of(...), array_column(app(AttributeFields::class)->of($this->type), null, 'code')));
        $early = $report($this->drill);
        $this->register()->save($this->workspace, $this->drill->id, $early);
        $this->assertCount(1, $this->register()->read($this->workspace)['proposals']);

        // The card becomes a card of another drill: what was proven is neither written nor inherited by its first search.
        $this->drill->update(['name' => 'Дриль Bosch X2']);
        $state = $this->register()->read($this->workspace);
        $this->assertSame([0, 1, 0], [count($state['proposals']), count($state['questions']['mass']['rows']), $this->register()->write($this->actor, $this->workspace)]);
        // A search that began before the change brings nothing about the new goods.
        ProductCharacteristic::query()->delete();
        $this->register()->save($this->workspace, $this->drill->id, $early);
        $this->assertSame(0, ProductCharacteristic::query()->count());

        $this->register()->save($this->workspace, $this->drill->id, $report($this->drill));
        $this->assertSame(1, $this->register()->write($this->actor, $this->workspace));
        // Other words in the name do not question what stands in the card, another barcode does.
        $ready = fn (): int => $this->register()->read($this->workspace)['products'][0]['unsourced'];
        $this->drill->update(['barcode_ean' => '5099206027299']);
        $this->assertSame(1, $ready());
    }

    #[Test]
    public function what_a_model_leaves_to_the_shop_is_asked_again_and_an_exemption_of_a_person_is_not(): void
    {
        $this->register()->save($this->workspace, $this->drill->id, new AttributeReport(new AttributeSubject('X1'), 'm', [], [], [], '0', ofTheShop: ['case']));
        $this->assertContains('case', array_column($this->register()->toSearch($this->workspace, $this->drill->refresh()), 'code'));
        $this->found(['case' => ['confirmed', 'metal', 'metal']]);
        $this->assertSame(1, $this->register()->write($this->actor, $this->workspace));
    }

    #[Test]
    public function a_later_search_does_not_erase_what_an_earlier_one_found(): void
    {
        $this->found(['chuck' => ['conflict', '7', 'Швидкозатискний'], 'mass' => ['confirmed', '1.8', '1.8']]);
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний'], 'mass' => ['missing', null, '']]);

        $rows = ProductCharacteristic::query()->get()->keyBy('field_definition_id');
        $this->assertSame([CharacteristicState::Proven, '1.8'], [$rows[$this->bindings['mass']->field_definition_id]->state, $rows[$this->bindings['mass']->field_definition_id]->value]);
        $this->assertSame(CharacteristicState::Proven, $rows[$this->bindings['chuck']->field_definition_id]->state);
    }

    #[Test]
    public function a_characteristic_that_makes_no_sense_is_answered_once_for_the_type_of_goods(): void
    {
        $versions = ProcessVersions::of(NameSettings::class);
        $draft = $versions->saveDraft($this->manager, $this->workspace, [...NameSettings::defaults(), 'types' => [[...NameSettings::newWord('підставка'), 'id' => 'stand'], [...NameSettings::newWord('дриль'), 'id' => 'drill']]]);
        $versions->activate($this->manager, $this->workspace, $draft->id);
        // A dictionary saved before the platform knew this setting has no such key.
        $saved = json_decode(DB::table('ai_process_versions')->where('id', $draft->id)->value('settings'), true);
        $saved['types'] = array_map(static fn (array $row): array => array_diff_key($row, ['without' => true]), $saved['types']);
        DB::table('ai_process_versions')->where('id', $draft->id)->update(['settings' => json_encode($saved)]);
        $stand = $this->product('Підставка Bosch A');
        $second = $this->product('Підставка Bosch B');

        $this->assertSame(2, $this->register()->exempt($this->actor, $this->workspace, $stand->id, 'chuck', forType: true));
        $later = $this->product('Підставка Bosch C');
        $this->assertSame(1, $this->register()->applyRules($this->workspace, [$later->id, $this->drill->id]));

        $this->assertSame(['mass', 'case'], array_column($this->register()->toSearch($this->workspace, $later), 'code'));
        $this->assertSame(['chuck', 'mass', 'case'], array_column($this->register()->toSearch($this->workspace, $this->drill), 'code'));
        $completeness = app(ProductCompletenessService::class)->projectMany([$second, $this->drill]);
        $this->assertSame([1, 2], [$completeness[$second->id]->requiredCount, $completeness[$this->drill->id]->requiredCount]);
        $this->assertSame(1, app(ProductCompletenessService::class)->project($second)->requiredCount);
    }

    #[Test]
    public function a_product_without_a_set_of_characteristics_is_not_called_ready(): void
    {
        $bare = ProductType::query()->create(['workspace_id' => $this->workspace->id, 'code' => 'bare', 'localized_labels' => ['uk' => 'Інше'], 'status' => 'active', 'is_default' => false, 'structure_revision' => 1]);
        $this->product('Викрутка', $bare);

        $state = $this->register()->read($this->workspace);
        $this->assertSame([2, 1, 0], [$state['checked'], $state['empty'], $state['ready']]);
    }

    #[Test]
    public function the_page_shows_and_answers_and_a_stranger_may_not_write(): void
    {
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний'], 'mass' => ['missing', null, '']]);
        $this->actingAs($this->actor);
        $page = Livewire::test(ManageCharacteristics::class)->assertOk()->assertSee('Дриль Bosch X1');
        foreach (['proposals' => 'a.example', 'questions' => 'mass', 'changes' => __('characteristics_page.nothing_here')] as $tab => $text) {
            $page->set('tab', $tab)->assertSee($text);
        }
        $page->callAction('writeAll');
        $page->set('answers.'.$this->drill->id.'-mass', '1.8')->call('decide', $this->drill->id, 'mass');
        $this->assertSame(['7', '1.8'], [$this->value('chuck'), $this->value('mass')]);
        $page->set('tab', 'changes')->assertSee('1.8');

        $this->expectException(AuthorizationException::class);
        $this->register()->write($this->manager, $this->workspace);
    }

    #[Test]
    public function a_search_that_could_cost_more_than_the_agreed_sum_is_not_started(): void
    {
        $this->budget('10');
        $this->aiModel();
        dispatch_sync(new ResearchCharacteristicsJob((string) $this->workspace->id, [$this->drill->id], '0.000100'));

        Http::assertNothingSent();
        $this->assertSame(0, ProductCharacteristic::query()->count());
    }

    #[Test]
    public function what_the_store_fills_itself_and_what_the_platform_keeps_already_is_no_question(): void
    {
        $this->field('mg_updated_at', AttributeDataType::Date, true);
        $this->field('mg_thumbnail_label', AttributeDataType::Text, false);
        $this->field('mg_vendor', AttributeDataType::Text, true);
        $this->field('mg_torque', AttributeDataType::Decimal, true);
        $this->seed([ConnectorFoundationSeeder::class, CanonicalActiveFieldSeeder::class]);
        $account = $this->createConnectorAccount($this->workspace);
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $snapshot = $this->publishAuthoritativeSnapshot($account, ['updated_at', 'thumbnail_label', 'vendor', 'torque']);
        foreach (['updated_at' => 'system_or_dedicated_owner', 'thumbnail_label' => 'system_or_dedicated_owner', 'vendor' => 'workspace_custom', 'torque' => 'workspace_custom'] as $key => $disposition) {
            ConnectorSchemaFieldClassification::query()->create(['workspace_id' => $this->workspace->id, 'connector_account_id' => $account->id, 'connector_schema_source_id' => $source->id,
                'external_field_key' => $key, 'latest_snapshot_field_id' => ConnectorSchemaSnapshotField::query()->where('snapshot_id', $snapshot->id)->where('external_field_key', $key)->value('id'), 'behavior_class' => 'x', 'behavior_signature' => [],
                'disposition' => $disposition, 'mapping_strategy' => 'x', 'classifier_version' => 'x', 'reason_code' => 'x', 'classified_canonical_hash' => str_repeat('a', 64), 'computed_at' => now()]);
        }
        $configuration = SyncConfiguration::query()->create(['workspace_id' => $this->workspace->id, 'connector_account_id' => $account->id, 'data_domain' => SyncDataDomain::Products, 'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value], 'operational_state' => SyncConfigurationOperationalState::Enabled, 'configuration_revision' => 'r1']);
        FieldMapping::query()->create(['workspace_id' => $this->workspace->id, 'sync_configuration_id' => $configuration->id, 'external_field_key' => 'vendor',
            'field_binding_id' => FieldBinding::withoutWorkspaceScope()->whereNull('workspace_id')->where('object_type', FieldObjectType::Product)->value('id')]);

        $this->assertSame(['chuck', 'mass', 'case', 'mg_torque'], array_column($this->register()->toSearch($this->workspace, $this->drill), 'code'));
        $this->assertSame(3, app(ProductCompletenessService::class)->project($this->drill)->requiredCount);
    }

    #[Test]
    public function a_product_with_only_the_common_fields_of_the_platform_is_shown_as_one_without_a_set(): void
    {
        $common = ProductType::withoutWorkspaceScope()->where('workspace_id', $this->workspace->id)->where('is_default', true)->first()
            ?? ProductType::query()->create(['workspace_id' => $this->workspace->id, 'code' => 'common', 'localized_labels' => ['uk' => 'Загальний'], 'status' => 'active', 'is_default' => true, 'structure_revision' => 1]);
        $this->product('Рукавиці робочі', $common);
        $state = $this->register()->read($this->workspace);

        $this->assertSame([2, 1, 1, 0], [$state['checked'], $state['empty'], $state['unsearched'], $state['ready']]);
        $this->assertSame([['Дрилі', false], [null, true]], array_map(static fn (array $row): array => [$row['type'], $row['is_empty']], $state['products']));
        $this->actingAs($this->actor);
        Livewire::test(ManageCharacteristics::class)->assertSee(__('characteristics_page.no_fields'))->assertSee('Дрилі');
    }

    #[Test]
    public function the_article_of_the_supplier_is_searched_and_not_the_number_of_our_card(): void
    {
        SourceRecord::query()->create(['workspace_id' => $this->workspace->id, 'data_source_id' => $this->drill->data_source_id, 'external_model' => 'product.template', 'external_id' => '1', 'product_id' => $this->drill->id,
            'source_snapshot' => ['origin_supplier_code' => 'GSB-120'], 'source_hash' => 'x']);

        $this->assertSame('GSB-120', AttributeSubject::ofProduct($this->drill)->code);
        $this->assertNull(AttributeSubject::ofProduct($this->product('Дриль Bosch X2'))->code);
    }

    #[Test]
    public function a_value_of_another_version_or_of_an_older_check_of_quotes_is_not_put_by_the_common_button(): void
    {
        $this->drill->update(['name' => 'Дриль Bosch X1, Gen 1']);
        $this->found(['chuck' => ['confirmed', '7', 'Швидкозатискний']]);
        $this->assertCount(1, $this->register()->read($this->workspace)['proposals']);
        $this->drill->update(['name' => 'Дриль Bosch X1, Gen 2']);
        $this->assertSame([0, null], [$this->register()->write($this->actor, $this->workspace), $this->value('chuck')]);

        $this->drill->update(['name' => 'Дриль Bosch X1, Gen 1']);
        $field = array_column(app(AttributeFields::class)->of($this->type), null, 'code')['chuck'];
        $older = sha1(json_encode([ProofRules::VERSION, ProofRules::rule(), $field->type, $field->unit, $field->tolerance, $field->safety, [], $field->part, $field->limited], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        $row = ProductCharacteristic::query()->where('value', '7')->sole();
        $current = $row->proven_by;
        $row->update(['proven_by' => $older]);
        $this->assertSame([0, null], [$this->register()->write($this->actor, $this->workspace), $this->value('chuck')]);
        $row->update(['proven_by' => $current]);
        $this->assertSame([1, '7'], [$this->register()->write($this->actor, $this->workspace), $this->value('chuck')]);
    }
}
