<?php

namespace Tests\Feature\Connectors;

use App\Enums\AiProcessVersionStatus;
use App\Enums\ConnectorDiscoveryRunStatus;
use App\Enums\ConnectorDiscoveryRunTrigger;
use App\Enums\ConnectorSchemaFieldDisposition;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Jobs\Connectors\ConnectorDiscoveryRunJob;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\AdobeProductTypeAttributeSetDefault;
use App\Models\AiProcessVersion;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\ConnectorDiscoveryRun;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\DataSource;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductVariantAxis;
use App\Models\SourceRecord;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\ProductFacts;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameSettings;
use App\Services\Catalog\CategoryDeleteImpactService;
use App\Services\Catalog\CategoryTreeMutationService;
use App\Services\Connectors\AdobeProductAttributeSetFieldMaterializer;
use App\Services\Connectors\ConnectedAttributeSetsRefresher;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Services\ProductStructure\BasicProductStructureReconciler;
use App\Services\ProductStructure\ForeignFields;
use App\Services\ProductStructure\ProductTypeByCategory;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class ProductTypeByCategoryTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
        $this->configureAdobeProductsExportSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_SYNC_MAPPINGS,
            WorkspacePermissions::MANAGE_SYNC_MAPPINGS,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private ConnectorAccount $account;

    private SyncConfiguration $configuration;

    /** @return list<array{0: string, 1: string}> two trades */
    public static function trades(): array
    {
        return ['children' => ['Дитячі коляски', 'Автокрісла'], 'furniture' => ['Дивани', 'Проєктори']];
    }

    /** @return array{0: AdobeProductAttributeSet, 1: AdobeProductAttributeSet} */
    private function twoSets(string $first = 'Дитячі коляски', string $second = 'Автокрісла'): array
    {
        $this->account = $this->createConnectorAccount();
        $this->configuration = $this->exportConfiguration($this->account);
        $sets = [$this->attributeSet($this->account, 10, $first), $this->attributeSet($this->account, 11, $second)];
        $this->structure($this->account, $this->attributes($sets));
        foreach ($sets as $set) {
            app(AdobeProductAttributeSetFieldMaterializer::class)->materialize($this->account, $this->configuration, $set->id);
        }

        return [$sets[0]->refresh(), $sets[1]->refresh()];
    }

    private function attributes(array $sets): array
    {
        return [
            'c_max' => ['text', 'Найбільша вага, кг', $sets],
            'c_first' => ['boolean', 'Лише перший', [$sets[0]]],
            'c_second' => ['boolean', 'Лише другий', [$sets[1]]],
        ];
    }

    private function category(string $name, ?AdobeProductAttributeSet $set = null): Category
    {
        $category = Category::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'name' => $name, 'slug' => Str::random(8), 'is_active' => true]);
        if ($set !== null) {
            $this->map($category, $set);
        }

        return $category;
    }

    private function map(Category $category, AdobeProductAttributeSet $set): ConnectorCategoryMapping
    {
        return ConnectorCategoryMapping::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'connector_account_id' => $set->connector_account_id,
            'category_id' => $category->id, 'external_category_id' => (string) random_int(1, 1_000_000), 'adobe_product_attribute_set_id' => $set->id]);
    }

    private function product(?Category $category, array $more = []): Product
    {
        return Product::withoutWorkspaceScope()->create($more + ['workspace_id' => $this->workspace->id, 'sku' => Str::random(10), 'name' => 'Товар', 'category_id' => $category?->id, 'is_active' => true]);
    }

    private function typeOf(Product $product): array
    {
        $product = Product::withoutWorkspaceScope()->findOrFail($product->id);

        return [(string) $product->product_type_id, $product->product_type_source];
    }

    private function basic(): string
    {
        return (string) app(BasicProductStructureReconciler::class)->ensureWorkspace((string) $this->workspace->id)->id;
    }

    private function binding(string $code): FieldBinding
    {
        return FieldBinding::withoutWorkspaceScope()->whereHas('fieldDefinition', fn ($query) => $query->withoutGlobalScopes()->where('code', $code))->with('fieldDefinition')->firstOrFail();
    }

    private function codesOf(AdobeProductAttributeSet $set): array
    {
        return ProductTypeFieldPlacement::withoutWorkspaceScope()->where('product_type_id', $set->refresh()->product_type_id)
            ->with('fieldBinding.fieldDefinition')->get()->pluck('fieldBinding.fieldDefinition.code')->filter(fn ($code) => str_starts_with($code, 'mg_'))->sort()->values()->all();
    }

    /** @param array<string, Category|null> $types word of the dictionary => its category */
    private function dictionary(array $types): void
    {
        AiProcessVersion::query()->where('process', NameSettings::process())->delete();
        $rows = [];
        foreach ($types as $word => $category) {
            $rows[] = [...NameSettings::newWord($word), 'words' => ['uk' => $word, 'ru' => $word, 'en' => $word, 'de' => $word], 'category' => $category?->id];
        }
        AiProcessVersion::query()->create(['workspace_id' => $this->workspace->id, 'process' => NameSettings::process(), 'version' => 1,
            'status' => AiProcessVersionStatus::Active, 'settings' => ['types' => $rows]]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> two trades */
    public static function goods(): array
    {
        return ['children' => ['Коляска', 'Автокрісло', 'Телескоп', 'Дощовик'], 'furniture' => ['Диван', 'Проєктор', 'Килим', 'Чохол']];
    }

    #[Test]
    #[DataProvider('goods')]
    public function a_wrong_category_gives_no_foreign_characteristics(string $first, string $second, string $unknown, string $unlinked): void
    {
        [$setOne, $setTwo] = $this->twoSets();
        [$one, $two, $free] = [$this->category('Перша', $setOne), $this->category('Друга', $setTwo), $this->category('Без словника', $setTwo)];
        $child = $this->category('Підкатегорія', $setOne);
        $child->update(['parent_id' => $one->id]);
        $this->dictionary([$first => $one, $second => $two, $unlinked => null]);
        [$typeOne, $typeTwo] = [(string) $setOne->refresh()->product_type_id, (string) $setTwo->refresh()->product_type_id];

        $cases = [
            'confirmed' => [$one, "$first Brand X1", $typeOne],
            'confirmed by the category above' => [$child, "$first Brand X1", $typeOne],
            'another category' => [$one, "$second Brand X1", null],
            'a word nobody knows' => [$one, "$unknown Brand X1", null],
            'a type without a category' => [$one, "$unlinked Brand X1", null],
            'a category without links' => [$free, "$unknown Brand X1", $typeTwo],
            'a category without links against the name' => [$free, "$first Brand X1", null],
        ];
        $products = [];
        foreach ($cases as $case => [$category, $name, $type]) {
            $products[$case] = $this->product($category, ['name' => $name]);
            $this->assertSame([$type ?? $this->basic(), $type === null ? null : 'category'], $this->typeOf($products[$case]), $case);
        }

        // The same answer when the types are given to the products that wait, and when a product is moved.
        Product::withoutWorkspaceScope()->whereKey(collect($products)->pluck('id'))->update(['product_type_id' => $this->basic(), 'product_type_source' => null]);
        $result = app(ProductTypeByCategory::class)->assign((string) $this->workspace->id);
        $this->assertSame([3, 4], [$result['assigned'], $result['not_confirmed']]);
        foreach ($cases as $case => [, , $type]) {
            $this->assertSame([$type ?? $this->basic(), $type === null ? null : 'category'], $this->typeOf($products[$case]), $case);
        }
        $this->assertCount(4, app(ProductTypeByCategory::class)->notConfirmed((string) $this->workspace->id));
        $products['another category']->refresh()->update(['category_id' => $two->id]);
        $this->assertSame([$typeTwo, 'category'], $this->typeOf($products['another category']));
        $products['confirmed']->refresh()->update(['category_id' => $two->id]);
        $this->assertSame([$this->basic(), null], $this->typeOf($products['confirmed']));
    }

    #[Test]
    public function a_type_is_taken_back_when_the_dictionary_starts_to_speak_against_the_category(): void
    {
        [$setOne, $setTwo] = $this->twoSets();
        [$one, $two] = [$this->category('Перша', $setOne), $this->category('Друга', $setTwo)];
        $wrong = $this->product($one, ['name' => 'Телескоп Z1']);
        $chosen = $this->product($one, ['name' => 'Телескоп Z2']);
        $chosen->refresh()->forceFill(['product_type_id' => $setOne->refresh()->product_type_id, 'product_type_source' => 'manual'])->save();
        // A person has said that the category is right.
        $believed = $this->product($one, ['name' => 'Телескоп Z3']);
        $believed->refresh()->update(['category_confirmed' => true]);
        $this->assertSame((string) $setOne->product_type_id, $this->typeOf($wrong)[0]);

        $this->dictionary(['Коляска' => $one, 'Телескоп' => $two]);
        $result = app(ProductTypeByCategory::class)->assign((string) $this->workspace->id);

        $this->assertSame([1, 1], [$result['taken_back'], $result['not_confirmed']]);
        $this->assertSame([$this->basic(), null], $this->typeOf($wrong));
        $this->assertSame([(string) $setOne->product_type_id, 'manual'], $this->typeOf($chosen));
        $this->assertSame([(string) $setOne->product_type_id, 'category'], $this->typeOf($believed));
        $believed->refresh()->update(['category_id' => $two->id]);
        $this->assertFalse($believed->refresh()->category_confirmed);
    }

    #[Test]
    public function the_name_of_the_supplier_decides_and_not_the_one_the_platform_has_written(): void
    {
        [$setOne] = $this->twoSets();
        $one = $this->category('Перша', $setOne);
        $this->dictionary(['Коляска' => $one]);
        $product = $this->product($one, ['name' => 'Товар тестовий X1']);
        $this->assertSame($this->basic(), $this->typeOf($product)[0]);
        $source = DataSource::factory()->create(['workspace_id' => $this->workspace->id]);
        SourceRecord::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'data_source_id' => $source->id, 'product_id' => $product->id,
            'external_model' => 'product.template', 'external_id' => '1', 'source_snapshot' => ['origin_supplier_name' => 'Коляска X1'], 'first_seen_at' => now(), 'last_seen_at' => now()]);

        app(ProductTypeByCategory::class)->assign((string) $this->workspace->id);
        $this->assertSame((string) $setOne->refresh()->product_type_id, $this->typeOf($product)[0]);
    }

    #[Test]
    #[DataProvider('trades')]
    public function a_product_gets_the_type_of_its_category_and_follows_it(string $first, string $second): void
    {
        [$one, $two] = $this->twoSets($first, $second);
        $a = $this->category('A', $one);
        $sameType = $this->category('A2', $one);
        $b = $this->category('B', $two);
        $unknown = $this->category('C');

        $product = $this->product($a);
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($product));
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($this->product($sameType)));

        $product->update(['category_id' => $b->id]);
        $this->assertSame([$two->product_type_id, 'category'], $this->typeOf($product));

        $product->update(['category_id' => $unknown->id]);
        $this->assertSame([$this->basic(), null], $this->typeOf($product));
        $this->assertSame([$this->basic(), null], $this->typeOf($this->product(null)));
    }

    #[Test]
    public function a_category_that_may_mean_several_types_waits_for_a_person(): void
    {
        [$one, $two] = $this->twoSets();
        $category = $this->category('A', $one);
        // It had its type while only one was possible; a choice of a person is another matter.
        $product = $this->product($category);
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($product));
        $chosen = $this->product($category, []);
        $chosen->forceFill(['product_type_id' => $two->product_type_id])->save();
        // The second type of the shop shares the same set.
        AdobeProductTypeAttributeSetDefault::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'connector_account_id' => $this->account->id,
            'product_type_id' => $two->product_type_id, 'adobe_product_attribute_set_id' => $one->id]);

        $this->assertSame([$this->basic(), null], $this->typeOf($product));
        $product = $this->product($category);
        $this->assertSame([$this->basic(), null], $this->typeOf($product));
        $this->assertSame(2, app(ProductTypeByCategory::class)->assign((string) $this->workspace->id)['several_types']);
        $this->assertSame([$two->product_type_id, 'manual'], $this->typeOf($chosen));

        AdobeProductTypeAttributeSetDefault::withoutWorkspaceScope()->sole()->delete();
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($product));
        ConnectorCategoryMapping::withoutWorkspaceScope()->sole()->delete();
        $this->assertSame([$this->basic(), null], $this->typeOf($product));
    }

    #[Test]
    public function the_refresh_adds_what_is_new_and_keeps_the_corrections_of_a_person(): void
    {
        [$one, $two] = $this->twoSets();
        $attributes = ['c_list' => ['select', 'Список', [$one, $two]], 'c_other' => ['text', 'Інше', [$one]]] + $this->attributes([$one, $two]);
        $this->structure($this->account, $attributes);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->where('last_external_field_key', 'c_list')->sole();
        $option = fn (string $id, string $label) => AdobeProductAttributeOptionLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $lineage->workspace_id, 'connector_account_id' => $lineage->connector_account_id, 'connector_schema_source_id' => $lineage->connector_schema_source_id,
            'adobe_product_attribute_lineage_id' => $lineage->id, 'provider_option_id' => $id, 'default_label' => $label, 'labels_by_store' => [], 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $option('20', 'Литі');
        $refresher = app(ConnectedAttributeSetsRefresher::class);
        $refresher->refresh($this->account);

        $list = $this->binding('mg_c_list');
        $mapping = fn (string $code, AdobeProductAttributeSet $set) => FieldMapping::withoutWorkspaceScope()->where('field_binding_id', $this->binding($code)->id)->where('adobe_product_attribute_set_id', $set->id)->first();
        $pairs = fn (AdobeProductAttributeSet $set): array => FieldOptionMapping::withoutWorkspaceScope()->where('field_mapping_id', $mapping('mg_c_list', $set)->id)->orderBy('internal_option_key')->pluck('external_option_value', 'internal_option_key')->all();
        $this->assertSame([10 => '10', 20 => '20'], $pairs($one));

        // A person corrects a pair and the name of an option, removes one pair and one link.
        FieldOptionMapping::withoutWorkspaceScope()->where('field_mapping_id', $mapping('mg_c_list', $one)->id)->where('internal_option_key', '10')->update(['external_option_value' => '20']);
        FieldOptionMapping::withoutWorkspaceScope()->where('field_mapping_id', $mapping('mg_c_list', $one)->id)->where('internal_option_key', '20')->delete();
        $rules = $list->fieldDefinition->validation_rules;
        $rules['options'][0]['labels']['uk'] = 'Виправлено';
        $list->fieldDefinition->update(['validation_rules' => $rules]);
        $mapping('mg_c_other', $one)->delete();
        $option('30', 'Гелеві');
        $refresher->refresh($this->account);

        $this->assertSame([10 => '20', 30 => '30'], $pairs($one));
        $this->assertSame([10 => '10', 20 => '20', 30 => '30'], $pairs($two));
        $this->assertSame(['Виправлено', 'Литі', 'Гелеві'], array_column(array_column($this->binding('mg_c_list')->fieldDefinition->validation_rules['options'], 'labels'), 'uk'));
        $this->assertNull($mapping('mg_c_other', $one));
        $this->assertContains('mg_c_other', $this->codesOf($one));
    }

    #[Test]
    public function what_a_person_has_chosen_is_kept(): void
    {
        [$one, $two] = $this->twoSets();
        $a = $this->category('A', $one);
        $b = $this->category('B', $two);
        $product = $this->product($a);
        $product->forceFill(['product_type_id' => $two->product_type_id])->save();
        $this->assertSame([$two->product_type_id, 'manual'], $this->typeOf($product));

        // Even the default type, when a person chose it, and even with a model loaded without these columns.
        $basic = $this->product($a);
        $basic->forceFill(['product_type_id' => $this->basic()])->save();
        Product::withoutWorkspaceScope()->select(['id', 'workspace_id', 'category_id'])->findOrFail($basic->id)->update(['category_id' => $b->id]);
        app(ProductTypeByCategory::class)->assign((string) $this->workspace->id);

        $this->assertSame([$two->product_type_id, 'manual'], $this->typeOf($product));
        $this->assertSame([$this->basic(), 'manual'], $this->typeOf($basic));
    }

    #[Test]
    public function products_that_wait_get_their_type_when_the_category_is_mapped(): void
    {
        [$one] = $this->twoSets();
        $category = $this->category('A');
        $product = $this->product($category);
        $withChoice = $this->product($category);
        ProductVariantAxis::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'product_id' => $withChoice->id,
            'field_binding_id' => $this->binding('color')->id, 'position' => 1]);
        $mapping = $this->map($category, $one);

        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($product));
        $this->assertSame([$this->basic(), null], $this->typeOf($withChoice));

        // Once the type has the colour as well, the choice of a buyer is no obstacle.
        ProductTypeFieldPlacement::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'product_type_id' => $one->product_type_id,
            'product_type_group_placement_id' => ProductTypeFieldPlacement::withoutWorkspaceScope()->where('product_type_id', $one->product_type_id)->value('product_type_group_placement_id'),
            'field_binding_id' => ProductVariantAxis::withoutWorkspaceScope()->sole()->field_binding_id, 'sort_order' => 1, 'required_for_completeness' => false]);
        $mapping->delete();
        $this->map($category, $one);
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($withChoice));
    }

    #[Test]
    public function the_command_shows_numbers_and_writes_only_when_told(): void
    {
        [$one] = $this->twoSets();
        $product = $this->product($this->category('A', $one));
        // A product from before this rule.
        Product::withoutWorkspaceScope()->whereKey($product->id)->update(['product_type_id' => $this->basic(), 'product_type_source' => null]);

        $this->artisan('products:assign-types')->expectsOutputToContain('assigned          1')->assertSuccessful();
        $this->assertSame([$this->basic(), null], $this->typeOf($product));
        $this->artisan('products:assign-types', ['--apply' => true])->assertSuccessful();
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($product));
    }

    #[Test]
    #[DataProvider('trades')]
    public function values_of_another_type_are_stored_but_no_fact_about_the_product(string $first, string $second): void
    {
        [$one, $two] = $this->twoSets($first, $second);
        $product = $this->product($this->category('A', $one));
        foreach (['mg_c_max' => '22', 'mg_c_first' => true, 'mg_c_second' => true] as $code => $value) {
            app(GovernedDynamicFieldValueWriter::class)->setIfCurrentValue((string) $this->workspace->id, FieldObjectType::Product, $product->id, (string) $this->binding($code)->id, null, $value);
        }
        $facts = fn (): array => array_values(array_filter(array_keys(app(ProductFacts::class)->of($this->workspace, [$product->id])[$product->id]), fn ($code) => str_starts_with($code, 'mg_')));
        $names = function () use ($product): array {
            $catalog = app(NameCatalog::class);
            $codes = array_keys($catalog->products($this->workspace, 1, [$product->id], array_keys($catalog->fields($this->workspace, withYesNo: true)))[0]->fields);

            return array_values(array_filter($codes, fn ($code) => str_starts_with($code, 'mg_')));
        };

        $this->assertEqualsCanonicalizing(['mg_c_first', 'mg_c_max'], $facts());
        $this->assertEqualsCanonicalizing(['mg_c_first', 'mg_c_max'], $names());

        $product->forceFill(['product_type_id' => $two->product_type_id])->save();
        $this->assertEqualsCanonicalizing(['mg_c_max', 'mg_c_second'], $facts());
        $this->assertEqualsCanonicalizing(['mg_c_max', 'mg_c_second'], $names());

        // While the type is unknown nothing of any category is used, asked or offered.
        $product->forceFill(['product_type_id' => $this->basic()])->save();
        $this->assertSame([], $facts());
        $this->assertSame([], $names());
        $this->assertSame(3, ProductFieldValue::withoutWorkspaceScope()->where('product_id', $product->id)->count());
    }

    #[Test]
    public function a_connected_set_keeps_its_fields_up_to_date_without_the_button(): void
    {
        [$one, $two] = $this->twoSets();
        $type = $one->product_type_id;
        $two->forceFill(['product_type_id' => null])->save();
        $one->update(['name' => 'Коляски 2027']);
        $this->structure($this->account, ['c_new' => ['select', 'Новий', [$one, $two]]] + $this->attributes([$one, $two]));
        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->where('adobe_product_attribute_set_id', $one->id)
            ->whereIn('adobe_product_attribute_lineage_id', AdobeProductAttributeLineage::withoutWorkspaceScope()->where('last_external_field_key', 'c_first')->select('id'))
            ->update(['missing_since' => now()]);
        $revision = fn (): int => (int) ProductType::withoutWorkspaceScope()->findOrFail($type)->structure_revision;
        $before = $revision();
        $types = ProductType::withoutWorkspaceScope()->count();

        app(ConnectedAttributeSetsRefresher::class)->refresh($this->account);

        $this->assertSame(['mg_c_max', 'mg_c_new'], $this->codesOf($one));
        $this->assertSame($type, $one->refresh()->product_type_id);
        $this->assertSame($types, ProductType::withoutWorkspaceScope()->count());
        $this->assertNull($two->refresh()->product_type_id);
        $this->assertSame($before + 1, $revision());

        $configuration = $this->configuration->refresh()->configuration_revision;
        app(ConnectedAttributeSetsRefresher::class)->refresh($this->account);
        $this->assertSame($before + 1, $revision());
        $this->assertSame($configuration, $this->configuration->refresh()->configuration_revision);
    }

    #[Test]
    public function a_new_attribute_of_a_connected_set_is_read_once_in_nobodys_name(): void
    {
        Queue::fake();
        [$one] = $this->twoSets();
        $refresher = app(ConnectedAttributeSetsRefresher::class);
        ConnectorDiscoveryRun::withoutWorkspaceScope()->where('connector_account_id', $this->account->id)
            ->update(['status' => ConnectorDiscoveryRunStatus::Succeeded, 'created_at' => now()->addMinute()]);
        $runs = fn (): int => ConnectorDiscoveryRun::withoutWorkspaceScope()->where('trigger', ConnectorDiscoveryRunTrigger::Scheduled)->count();

        $refresher->readNewAttributes($this->account);
        $this->assertSame(0, $runs());

        $this->travel(5)->minutes();
        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->where('adobe_product_attribute_set_id', $one->id)->limit(1)->update(['first_seen_at' => now()]);
        $this->travel(1)->minutes();
        $refresher->readNewAttributes($this->account);
        $refresher->readNewAttributes($this->account);

        $this->assertSame(1, $runs());
        $this->assertNull(ConnectorDiscoveryRun::withoutWorkspaceScope()->where('trigger', ConnectorDiscoveryRunTrigger::Scheduled)->sole()->initiated_by_user_id);
        Queue::assertPushed(ConnectorDiscoveryRunJob::class, 1);
    }

    /** Every stored value the type of a product depends on, changed one at a time while the product exists. */
    #[Test]
    public function every_value_the_type_depends_on_is_followed_when_it_changes(): void
    {
        [$one, $two] = $this->twoSets();
        $a = $this->category('A', $one);
        $b = $this->category('B', $two);
        $product = $this->product($a);
        $refresher = app(ConnectedAttributeSetsRefresher::class);
        $first = [$one->product_type_id, 'category'];
        $second = [$two->product_type_id, 'category'];
        $waits = [$this->basic(), null];
        $this->assertSame($first, $this->typeOf($product));

        $product->update(['name' => 'Інша назва', 'sku' => 'OTHER']);
        $this->assertSame($first, $this->typeOf($product), 'other fields of the product decide nothing');

        $product->update(['category_id' => null]);
        $this->assertSame($waits, $this->typeOf($product), 'category removed');
        $product->update(['category_id' => $a->id]);
        $this->assertSame($first, $this->typeOf($product), 'category given');

        $mapping = ConnectorCategoryMapping::withoutWorkspaceScope()->where('category_id', $a->id)->sole();
        $mapping->update(['adobe_product_attribute_set_id' => $two->id]);
        $this->assertSame($second, $this->typeOf($product), 'set of the category changed');
        $mapping->update(['adobe_product_attribute_set_id' => null]);
        $this->assertSame($waits, $this->typeOf($product), 'set of the category removed');
        $mapping->update(['adobe_product_attribute_set_id' => $one->id, 'external_category_id' => '777']);
        $this->assertSame($first, $this->typeOf($product), 'set of the category given back');

        $one->update(['name' => 'Нова назва']);
        $refresher->refresh($this->account);
        $this->assertSame($first, $this->typeOf($product), 'set renamed in the store');

        $one->update(['missing_since' => now()]);
        $refresher->refresh($this->account);
        $this->assertSame($waits, $this->typeOf($product), 'set gone from the store');
        $one->update(['missing_since' => null]);
        $refresher->refresh($this->account);
        $this->assertSame($first, $this->typeOf($product), 'set is back');

        $type = ProductType::withoutWorkspaceScope()->findOrFail($one->product_type_id);
        $type->update(['status' => 'archived']);
        $refresher->refresh($this->account);
        $this->assertSame($waits, $this->typeOf($product), 'type switched off');
        $type->update(['status' => 'active']);
        $refresher->refresh($this->account);
        $this->assertSame($first, $this->typeOf($product), 'type switched on');

        $default = AdobeProductTypeAttributeSetDefault::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'connector_account_id' => $this->account->id,
            'product_type_id' => $two->product_type_id, 'adobe_product_attribute_set_id' => $one->id]);
        $this->assertSame($waits, $this->typeOf($product), 'a second type shares the set');
        $default->update(['adobe_product_attribute_set_id' => $two->id]);
        $this->assertSame($first, $this->typeOf($product), 'the second type moved to another set');

        $product->forceFill(['product_type_id' => $two->product_type_id])->save();
        $product->update(['category_id' => $b->id]);
        $product->update(['category_id' => null]);
        $refresher->refresh($this->account);
        $this->assertSame([$two->product_type_id, 'manual'], $this->typeOf($product), 'a person decided');
    }

    #[Test]
    public function a_set_that_left_the_store_decides_nothing_even_through_the_second_link(): void
    {
        [$one, $two] = $this->twoSets();
        $category = $this->category('A', $one);
        AdobeProductTypeAttributeSetDefault::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'connector_account_id' => $this->account->id,
            'product_type_id' => $one->product_type_id, 'adobe_product_attribute_set_id' => $one->id]);
        $product = $this->product($category);
        $chosen = $this->product($category);
        $chosen->forceFill(['product_type_id' => $two->product_type_id])->save();
        $chosen->forceFill(['product_type_id' => $one->product_type_id])->save();
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($product));

        $one->update(['missing_since' => now()]);
        app(ConnectedAttributeSetsRefresher::class)->refresh($this->account);
        $this->assertSame([$this->basic(), null], $this->typeOf($product));
        $this->assertSame([$this->basic(), null], $this->typeOf($this->product($category)));
        $this->assertSame([$one->product_type_id, 'manual'], $this->typeOf($chosen));

        $one->update(['missing_since' => null]);
        app(ConnectedAttributeSetsRefresher::class)->refresh($this->account);
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($product));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function deleting_a_category_takes_its_type_back(bool $withDestination): void
    {
        [$one, $two] = $this->twoSets();
        $category = $this->category('A', $one);
        $destination = $this->category('B', $two);
        [$product, $chosen, $withChoice] = [$this->product($category), $this->product($category), $this->product($category)];
        $chosen->forceFill(['product_type_id' => $two->product_type_id])->save();
        $chosen->forceFill(['product_type_id' => $one->product_type_id])->save();
        ProductVariantAxis::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'product_id' => $withChoice->id,
            'field_binding_id' => $this->binding('color')->id, 'position' => 1]);
        app(GovernedDynamicFieldValueWriter::class)->setIfCurrentValue((string) $this->workspace->id, FieldObjectType::Product, $product->id, (string) $this->binding('mg_c_first')->id, null, true);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [WorkspacePermissions::MANAGE_PRODUCTS]);

        app(CategoryTreeMutationService::class)->deleteSingle($this->actor, $this->workspace, $category,
            $withDestination ? $destination->id : null, app(CategoryDeleteImpactService::class)->impact($this->workspace, $category));

        $this->assertSame($withDestination ? [$two->product_type_id, 'category'] : [$this->basic(), null], $this->typeOf($product));
        $this->assertSame([$one->product_type_id, 'manual'], $this->typeOf($chosen));
        // The next type has no colour to choose from, the common one has.
        $this->assertSame($withDestination ? [$one->product_type_id, 'category'] : [$this->basic(), null], $this->typeOf($withChoice));
        $this->assertSame(1, ProductFieldValue::withoutWorkspaceScope()->where('product_id', $product->id)->count());
        $this->assertArrayNotHasKey('mg_c_first', app(ProductFacts::class)->of($this->workspace, [$product->id])[$product->id]);
    }

    #[Test]
    public function an_attribute_that_left_its_last_set_belongs_to_no_product(): void
    {
        [$one, $two] = $this->twoSets();
        $products = [$this->product($this->category('A', $one)), $this->product($this->category('B', $two)), $this->product(null)];
        $own = FieldDefinition::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'code' => 'own_note', 'data_type' => 'boolean', 'scope' => 'workspace_custom',
            'localized_labels' => ['uk' => 'Власне поле'], 'is_localizable' => false, 'is_multi_value' => false, 'status' => 'active']);
        FieldBinding::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'field_definition_id' => $own->id, 'object_type' => FieldObjectType::Product,
            'storage_type' => 'dynamic', 'field_group' => 'characteristics', 'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []], 'sort_order' => 1, 'status' => 'active']);
        foreach ($products as $product) {
            foreach (['mg_c_first', 'own_note'] as $code) {
                app(GovernedDynamicFieldValueWriter::class)->setIfCurrentValue((string) $this->workspace->id, FieldObjectType::Product, $product->id, (string) $this->binding($code)->id, null, true);
            }
        }
        AdobeProductAttributeSetMembership::withoutWorkspaceScope()
            ->whereIn('adobe_product_attribute_lineage_id', AdobeProductAttributeLineage::withoutWorkspaceScope()->where('last_external_field_key', 'c_first')->select('id'))
            ->update(['missing_since' => now()]);
        app(ConnectedAttributeSetsRefresher::class)->refresh($this->account);

        foreach ($products as $product) {
            $facts = app(ProductFacts::class)->of($this->workspace, [$product->id])[$product->id];
            $this->assertArrayNotHasKey('mg_c_first', $facts);
            $this->assertArrayHasKey('own_note', $facts);
        }
        $this->assertSame(6, ProductFieldValue::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function types_from_before_the_rule_are_listed_and_follow_only_when_told(): void
    {
        [$one, $two] = $this->twoSets();
        $a = $this->category('A', $one);
        $unknown = $this->category('B');
        [$right, $wrong, $unlinked] = [$this->product($a), $this->product($a), $this->product($unknown)];
        Product::withoutWorkspaceScope()->whereKey([$wrong->id, $unlinked->id])->update(['product_type_id' => $two->product_type_id, 'product_type_source' => null]);
        Product::withoutWorkspaceScope()->whereKey($right->id)->update(['product_type_source' => null]);
        $rule = app(ProductTypeByCategory::class);

        $rule->assign((string) $this->workspace->id);
        $this->assertSame([$two->product_type_id, null], $this->typeOf($wrong));
        $this->assertSame([$wrong->id, $unlinked->id], array_column($rule->differing((string) $this->workspace->id), 'id'));
        $this->artisan('products:assign-types', ['--differing' => true])->expectsOutputToContain('differing 2')->assertSuccessful();
        $this->artisan('products:assign-types', ['--follow' => $wrong->id.','.$unlinked->id])->assertSuccessful();
        $this->assertSame([$two->product_type_id, null], $this->typeOf($wrong));

        $this->artisan('products:assign-types', ['--follow' => $wrong->id.','.$unlinked->id, '--apply' => true])->assertSuccessful();
        $this->assertSame([$one->product_type_id, 'category'], $this->typeOf($wrong));
        $this->assertSame([$this->basic(), null], $this->typeOf($unlinked));
        $this->assertSame([], $rule->differing((string) $this->workspace->id));
    }

    #[Test]
    public function another_company_is_never_touched(): void
    {
        [$one] = $this->twoSets();
        $category = $this->category('A', $one);
        $other = Workspace::query()->create(['name' => 'Other', 'is_default' => false]);

        $this->assertSame([], app(ProductTypeByCategory::class)->candidates((string) $other->id, (int) $category->id));
        $this->assertSame(0, array_sum(app(ProductTypeByCategory::class)->assign((string) $other->id)));
        $this->assertSame([], app(ForeignFields::class)->of((string) $other->id, [(string) $one->product_type_id]));
    }

    private function structure(ConnectorAccount $account, array $attributes): void
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $scope = ['workspace_id' => $account->workspace_id, 'connector_account_id' => $account->id, 'connector_schema_source_id' => $source->id];
        $seen = ['first_seen_at' => now(), 'last_seen_at' => now()];
        $snapshot = $this->publishAuthoritativeSnapshot($account, array_keys($attributes));
        foreach ($attributes as $key => [$input, $label, $sets]) {
            $field = ConnectorSchemaSnapshotField::withoutWorkspaceScope()->where('snapshot_id', $snapshot->id)->where('external_field_key', $key)->firstOrFail();
            $field->forceFill(['external_label' => $label, 'is_required' => false, 'normalized_payload' => (object) ['provider_metadata' => (object) ['frontend_input' => $input, 'backend_type' => $input === 'price' || $input === 'weight' ? 'decimal' : 'varchar']]])->save();
            ConnectorSchemaFieldClassification::withoutWorkspaceScope()->updateOrCreate($scope + ['external_field_key' => $key], [
                'latest_snapshot_field_id' => $field->id, 'disposition' => ConnectorSchemaFieldDisposition::WorkspaceCustom, 'behavior_class' => 't', 'behavior_signature' => ['provider' => 'adobe_commerce'],
                'mapping_strategy' => 't', 'classifier_version' => 't', 'reason_code' => 't', 'classified_canonical_hash' => $field->canonical_hash, 'computed_at' => now()]);
            $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->firstOrCreate($scope + ['provider_attribute_id' => abs(crc32($key))], ['last_external_field_key' => $key] + $seen);
            foreach ($sets as $set) {
                AdobeProductAttributeSetMembership::withoutWorkspaceScope()->firstOrCreate($scope + ['adobe_product_attribute_lineage_id' => $lineage->id, 'adobe_product_attribute_set_id' => $set->id], $seen);
            }
            if ($input === 'select') {
                AdobeProductAttributeOptionLineage::withoutWorkspaceScope()->firstOrCreate($scope + ['adobe_product_attribute_lineage_id' => $lineage->id, 'provider_option_id' => '10'], ['default_label' => 'Надувні', 'labels_by_store' => []] + $seen);
            }
        }
    }

    private function exportConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        return SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'materializer-revision-'.Str::random(4),
        ]);
    }

    private function attributeSet(ConnectorAccount $account, int $providerId, string $name): AdobeProductAttributeSet
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        return AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => $providerId,
            'name' => $name,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
