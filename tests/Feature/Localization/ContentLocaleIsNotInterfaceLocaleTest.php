<?php

namespace Tests\Feature\Localization;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Filament\Resources\ProductResource\Support\ProductWorkspaceFieldEditor;
use App\Models\AttributeGroup;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\Workspace;
use App\Services\Catalog\ProductListDataStateService;
use App\Services\ProductStructure\ProductCompletenessService;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\TestCase;

/**
 * Task A3: the interface language (`app()->getLocale()`) never selects the CONTENT locale.
 *
 * Classification of every getLocale() in ProductWorkspaceFieldEditor and ProductCompletenessService:
 *  - content   -> read/write key of a stored value, completeness  => ContentLocaleResolver
 *  - interface -> labels the user reads                           => unchanged
 *
 * The interface language is part of what each test sets up: every test calls app()->setLocale()
 * itself and never relies on the ambient value (APP_LOCALE of the environment can be any language).
 * tearDown() puts the configured language back.
 */
class ContentLocaleIsNotInterfaceLocaleTest extends TestCase
{
    use CreatesLocalizedProductFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        app()->setLocale(config('app.locale'));

        parent::tearDown();
    }

    /**
     * @return array{0: Workspace, 1: Product, 2: FieldBinding}
     */
    private function fixture(string $primary = 'uk', bool $useDefaultWorkspace = false): array
    {
        if ($useDefaultWorkspace) {
            // Field labels of the list summary are looked up in the ambient (default) workspace.
            $this->seed(WorkspaceSeeder::class);
            $workspace = Workspace::query()->where('is_default', true)->sole();
        } else {
            $workspace = $this->localizedWorkspace(['uk', 'ru', 'en', 'de'], $primary);
        }

        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'a3_type_'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'Тип'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'a3_group_'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'Група UK', 'ru' => 'Группа RU', 'en' => 'Group EN'],
            'status' => 'active',
        ]);
        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => $type->id,
            'attribute_group_id' => $group->id,
            'sort_order' => 100,
            'is_optional' => false,
            'default_active' => true,
        ]);
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'a3_copy_'.Str::lower(Str::random(6)),
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Підпис UK', 'ru' => 'Подпись RU', 'en' => 'Label EN'],
            'validation_rules' => null,
            'is_localizable' => true,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 100,
            'status' => AttributeStatus::Active,
        ]);
        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);

        $product = $this->localizedProduct($workspace);
        $product->forceFill(['product_type_id' => $type->id])->save();

        return [$workspace, $product, $binding];
    }

    /** @param array<string, string> $map */
    private function storeValue(Workspace $workspace, Product $product, FieldBinding $binding, array $map): void
    {
        ProductFieldValue::withoutWorkspaceScope()->updateOrCreate(
            ['workspace_id' => $workspace->id, 'product_id' => $product->id, 'field_binding_id' => $binding->id],
            ['value_jsonb' => $map],
        );
    }

    /** @return array<string, mixed> key-sorted: the database decides the key order of a JSON object */
    private function storedMap(Product $product, FieldBinding $binding): array
    {
        $map = (array) ProductFieldValue::withoutWorkspaceScope()
            ->where('product_id', $product->id)->where('field_binding_id', $binding->id)->sole()->value_jsonb;
        ksort($map, SORT_STRING);

        return $map;
    }

    #[Test]
    public function the_editor_reads_content_from_the_primary_locale_while_the_interface_is_russian(): void
    {
        [$workspace, $product, $binding] = $this->fixture();
        $this->storeValue($workspace, $product, $binding, ['uk' => 'Укр', 'ru' => 'Рус']);
        app()->setLocale('ru');

        $state = app(ProductWorkspaceFieldEditor::class)->formState($product);

        $this->assertSame('Укр', $state['values']['product'][$binding->id]);
        $snapshot = json_decode(Crypt::decryptString($state['snapshot_token']), true);
        $this->assertSame('uk', $snapshot['locale']);
    }

    #[Test]
    public function the_editor_writes_content_to_the_primary_locale_and_leaves_other_locales_alone(): void
    {
        [$workspace, $product, $binding] = $this->fixture();
        $this->storeValue($workspace, $product, $binding, ['uk' => 'Укр', 'ru' => 'Рус']);
        app()->setLocale('ru');
        $editor = app(ProductWorkspaceFieldEditor::class);

        $state = $editor->formState($product);
        $state['values']['product'][$binding->id] = 'Нове значення';
        $counts = $editor->apply($product, $state);

        $this->assertSame(1, $counts['changed']);
        $this->assertSameMap(['uk' => 'Нове значення', 'ru' => 'Рус'], $this->storedMap($product, $binding));
    }

    #[Test]
    public function switching_the_interface_language_between_open_and_save_does_not_make_the_form_stale(): void
    {
        [$workspace, $product, $binding] = $this->fixture();
        $this->storeValue($workspace, $product, $binding, ['uk' => 'Укр']);
        $editor = app(ProductWorkspaceFieldEditor::class);

        app()->setLocale('ru');
        $state = $editor->formState($product);
        $state['values']['product'][$binding->id] = 'Збережено';

        app()->setLocale('en');
        $editor->apply($product, $state);

        $this->assertSameMap(['uk' => 'Збережено'], $this->storedMap($product, $binding));
    }

    #[Test]
    public function the_editor_follows_the_workspace_primary_locale_when_it_is_not_uk(): void
    {
        [$workspace, $product, $binding] = $this->fixture('ru');
        $this->storeValue($workspace, $product, $binding, ['uk' => 'Укр', 'ru' => 'Рус']);
        app()->setLocale('uk');
        $editor = app(ProductWorkspaceFieldEditor::class);

        $state = $editor->formState($product);
        $this->assertSame('Рус', $state['values']['product'][$binding->id]);

        $state['values']['product'][$binding->id] = 'Оновлено';
        $editor->apply($product, $state);
        $this->assertSameMap(['uk' => 'Укр', 'ru' => 'Оновлено'], $this->storedMap($product, $binding));
    }

    #[Test]
    public function the_editor_labels_follow_the_interface_language(): void
    {
        [, $product] = $this->fixture();
        $editor = app(ProductWorkspaceFieldEditor::class);

        app()->setLocale('ru');
        $russian = $editor->schema($product);
        app()->setLocale('en');
        $english = $editor->schema($product);

        $this->assertSame('Группа RU', $russian[1]->getHeading());
        $this->assertSame('Group EN', $english[1]->getHeading());

        $fieldLabel = fn (array $schema): string => (string) $schema[1]->getDefaultChildComponents()[0]->getDefaultChildComponents()[0]->getLabel();
        $this->assertSame('Подпись RU', $fieldLabel($russian));
        $this->assertSame('Label EN', $fieldLabel($english));
    }

    #[Test]
    public function completeness_counts_the_primary_locale_and_ignores_the_interface_language(): void
    {
        [$workspace, $product, $binding] = $this->fixture();
        $service = app(ProductCompletenessService::class);

        // Only a Russian text exists: for a Ukrainian-primary workspace the required field is empty,
        // whatever language the person looking at the screen reads.
        $this->storeValue($workspace, $product, $binding, ['ru' => 'Тільки російською']);
        foreach (['uk', 'ru', 'en'] as $interface) {
            app()->setLocale($interface);
            $this->assertSame(0, $service->project($product)->filledCount, "interface {$interface}");
            $this->assertSame(0, $service->projectMany([$product])[$product->id]->filledCount, "interface {$interface}");
        }

        $this->storeValue($workspace, $product, $binding, ['ru' => 'Рус', 'uk' => 'Укр']);
        foreach (['uk', 'ru', 'en'] as $interface) {
            app()->setLocale($interface);
            $this->assertSame(1, $service->project($product)->filledCount, "interface {$interface}");
            $this->assertSame(1, $service->projectMany([$product])[$product->id]->filledCount, "interface {$interface}");
            $this->assertSame('uk', $service->project($product)->locale);
        }
    }

    #[Test]
    public function completeness_follows_a_non_uk_primary_locale_and_accepts_an_explicit_content_locale(): void
    {
        [$workspace, $product, $binding] = $this->fixture('ru');
        $this->storeValue($workspace, $product, $binding, ['ru' => 'Рус']);
        app()->setLocale('uk');
        $service = app(ProductCompletenessService::class);

        $this->assertSame(1, $service->project($product)->filledCount);
        $this->assertSame('ru', $service->project($product)->locale);
        // An explicit CONTENT locale (for example from the future translations tab) still wins.
        $this->assertSame(0, $service->project($product, 'de')->filledCount);
    }

    #[Test]
    public function the_product_list_data_state_judges_completeness_by_content_but_labels_by_the_interface_argument(): void
    {
        [$workspace, $product, $binding] = $this->fixture(useDefaultWorkspace: true);
        $this->storeValue($workspace, $product, $binding, ['ru' => 'Тільки російською']);
        // The ambient interface language is set explicitly (it is neither of the two label languages
        // asked for below), whatever APP_LOCALE of the environment is.
        app()->setLocale('en');
        $service = app(ProductListDataStateService::class);

        $ukrainian = $service->summarizeForProducts(collect([$product]), 'uk')[$product->id];
        $russian = $service->summarizeForProducts(collect([$product]), 'ru')[$product->id];

        $this->assertContains('Підпис UK', $ukrainian->missing);
        $this->assertContains('Подпись RU', $russian->missing);

        $this->storeValue($workspace, $product, $binding, ['uk' => 'Укр']);
        $this->assertNotContains('Підпис UK', $service->summarizeForProducts(collect([$product]), 'uk')[$product->id]->missing);
        $this->assertNotContains('Подпись RU', $service->summarizeForProducts(collect([$product]), 'ru')[$product->id]->missing);
    }
}
