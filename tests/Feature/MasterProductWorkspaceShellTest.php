<?php

namespace Tests\Feature;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\AttributeGroup;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspacePermission;
use App\Models\WorkspaceRole;
use App\Models\WorkspaceUser;
use App\Services\Catalog\ProductWorkspaceSummaryService;
use App\Services\ProductStructure\ProductStructureMutationService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\TestCase;

class MasterProductWorkspaceShellTest extends TestCase
{
    use CreatesBrandFixtures;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::query()->where('is_default', true)->sole();
        $this->admin = User::query()->create([
            'name' => 'Workspace shell admin',
            'email' => 'workspace-shell@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->grantWorkspacePermission(WorkspacePermissions::MANAGE_PRODUCTS);
    }

    #[Test]
    public function create_page_renders_the_full_master_card_shell_before_first_save(): void
    {
        Livewire::actingAs($this->admin)
            ->test(CreateProduct::class)
            ->assertSee('Для чернетки достатньо заповнити лише «Назва».')
            ->assertSee('Основна інформація')
            ->assertSee('Медіа')
            ->assertSee('Ціна')
            ->assertSee('Залишки')
            ->assertSee('Доставка та фізичні дані')
            ->assertSee('Варіанти')
            ->assertSee('Характеристики')
            ->assertSee('SEO та пошук')
            ->assertSee('Якість даних')
            ->assertSee('Канали публікації')
            ->assertSee('Потребує уваги')
            ->assertDontSee('Доступно після збереження чернетки.')
            ->assertSee('Створити з AI')
            ->assertSee('Заповнити з файлу')
            ->assertSee('Сімейство товару')
            ->assertSee('Внутрішня класифікація')
            ->assertSee('Стан у Master')
            ->assertSee('Чернетка')
            ->assertSee('Вага нетто')
            ->assertSee('Тип упаковки')
            ->assertSee('Зберегти')
            ->assertDontSee('Зберегти чернетку')
            ->assertSee('Зберегти й додати ще товар')
            ->assertDontSee('Імпортувати Excel / CSV')
            ->assertDontSee('URL товару на сайті');
    }

    #[Test]
    public function create_and_edit_keep_quiet_save_and_semantic_close_with_allowlisted_list_context(): void
    {
        $query = [
            'channel' => 'campaign-b-context',
            'search' => 'stroller',
            'filters' => ['status' => ['value' => 'working']],
            'sort' => 'sku:asc',
            'tableRecordsPerPage' => '50',
            'page' => '2',
            'returnUrl' => 'https://untrusted.example.test',
        ];
        $listContext = ProductResource::listContextParameters($query);

        $this->assertSame([
            'channel' => 'campaign-b-context',
            'search' => 'stroller',
            'sort' => 'sku:asc',
            'filters' => ['status' => ['value' => 'working']],
            'tableRecordsPerPage' => '50',
            'page' => 2,
        ], $listContext);

        $fallback = Js::from(ProductResource::getUrl('index', $listContext));
        $refreshKey = Js::from(ProductResource::LIST_REFRESH_STORAGE_KEY);
        $closeJs = "(() => { try { \$wire.savedDataHash = window.jsMd5(JSON.stringify(\$wire.data).split(String.fromCharCode(92)).join('')); } catch (e) {} try { localStorage.setItem({$refreshKey}, String(Date.now()) + ':' + String(Math.random())); } catch (e) {} if (window.opener && ! window.opener.closed) { window.close(); } if (! window.closed) { window.location.href = {$fallback}; } })();";

        $create = Livewire::withQueryParams($query)
            ->actingAs($this->admin)
            ->test(CreateProduct::class)
            ->assertActionVisible('close_page')
            ->assertSeeHtml('setUpUnsavedDataChangesAlert')
            ->mountAction('close_page')
            ->assertActionNotMounted()
            ->assertJs($closeJs)
            ->fillForm(['name' => 'Unsaved draft'])
            ->mountAction('close_page')
            ->assertMountedActionModalSee('Закрити без збереження?')
            ->assertMountedActionModalSee('Незбережені зміни товару буде втрачено.')
            ->unmountAction()
            ->assertSet('data.name', 'Unsaved draft')
            ->fillForm(['name' => 'Quiet create product'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotNotified();

        $product = $create->instance()->getRecord();
        $this->assertInstanceOf(Product::class, $product);
        $this->assertSame('Quiet create product', $product->fresh()->name);
        $create->assertRedirect(ProductResource::getUrl('edit', [
            'record' => $product,
            ...$listContext,
        ]));

        $edit = Livewire::withQueryParams($query)
            ->actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertActionVisible('close_page')
            ->assertSee('Перегляд')
            ->assertSeeHtml('setUpUnsavedDataChangesAlert')
            ->fillForm(['name' => 'Quiet edit product'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotNotified()
            ->assertNoRedirect()
            ->assertSet('data.name', 'Quiet edit product')
            ->mountAction('close_page')
            ->assertActionNotMounted()
            ->assertJs($closeJs)
            ->fillForm(['name' => 'Unsaved edit product'])
            ->mountAction('close_page')
            ->assertMountedActionModalSee('Закрити без збереження?')
            ->assertSet('data.name', 'Unsaved edit product')
            ->unmountAction()
            ->assertSet('data.name', 'Unsaved edit product')
            ->mountAction('close_page')
            ->callMountedAction()
            ->assertActionNotMounted()
            ->assertJs($closeJs);

        $this->assertSame('Quiet edit product', $product->fresh()->name);
    }

    #[Test]
    public function edit_page_renders_the_visible_master_product_workspace_sections(): void
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'WORKSPACE-001',
            'name' => 'Workspace stroller',
            'brand_id' => $this->brandFixture($this->workspace, 'BabyPark')->id,
            'description' => '<p>Workspace description</p>',
            'images' => [
                'https://example.test/media/main.jpg',
                'https://example.test/media/second.jpg',
            ],
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'WORKSPACE-001',
            'attributes' => [],
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee('Основна інформація')
            ->assertSee('Медіа')
            ->assertSee('Ціна')
            ->assertSee('Залишки')
            ->assertSee('Доставка та фізичні дані')
            ->assertSee('Варіанти')
            ->assertSee('Характеристики')
            ->assertSee('SEO та пошук')
            ->assertSee('Організація')
            ->assertSee('Якість даних')
            ->assertSee('Канали публікації')
            ->assertSee('Потребує уваги')
            ->assertDontSee('Імпортувати Excel / CSV')
            ->assertSee('Створити з AI')
            ->assertSee('Заповнити з файлу')
            ->assertSee('Покращити')
            ->assertSee('Видалити фон')
            ->assertSee('Підготувати для каналу')
            ->assertSee('Редагувати ціни')
            ->assertSee('Редагувати залишки')
            ->assertDontSee('Медіа варіантів')
            ->assertDontSee('Призначити варіантам')
            ->assertSee('Заповнити характеристики з файлу')
            ->assertSee('SEO-поля заповнюються вручну')
            ->assertSee('Отримати ключові слова')
            ->assertSee('Створити опис з AI')
            ->assertSee('Аналіз пошуку')
            ->assertSee('Related / Upsell / Cross-sell')
            ->assertSee('Master Product · 1С · SKU WORKSPACE-001')
            ->assertSee('Простий товар')
            ->assertSee('2 медіа · поточний Master-набір')
            ->assertSee('Стан у Master')
            ->assertSee('Окремо для кожного каналу')
            ->assertSee('data-testid="product-quality-panel"', false)
            ->assertSee('Перейти');
    }

    #[Test]
    public function pending_capability_modal_is_visible_and_does_not_mutate_product(): void
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'PENDING-UI-001',
            'name' => 'Pending capability product',
            'description' => '<p>Original description</p>',
            'meta_title' => 'Original SEO title',
            'meta_description' => 'Original SEO description',
            'url' => 'https://example.test/original',
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'PENDING-UI-001',
            'attributes' => [],
            'is_active' => true,
        ]);

        $before = $product->fresh()->only([
            'name',
            'description',
            'meta_title',
            'meta_description',
            'url',
        ]);

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->mountAction(
                TestAction::make('create_with_ai')
                    ->schemaComponent('basic_capability_actions'),
            )
            ->assertActionMounted(
                TestAction::make('create_with_ai')
                    ->schemaComponent('basic_capability_actions'),
            )
            ->assertMountedActionModalSee('Чекає на підключення')
            ->assertMountedActionModalSee(
                'AI підготує керовані пропозиції для Master-даних. Фактичні значення не будуть записані без звичайного підтвердження.',
            )
            ->unmountAction();

        $this->assertSame($before, $product->fresh()->only(array_keys($before)));
    }

    #[Test]
    public function pending_capability_copy_hides_internal_implementation_terms(): void
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'MERCHANT-COPY-001',
            'name' => 'Merchant copy product',
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'MERCHANT-COPY-001',
            'attributes' => [],
            'is_active' => true,
        ]);

        $pendingActions = [
            'create_with_ai' => [
                'basic_capability_actions',
                'AI підготує керовані пропозиції для Master-даних. Фактичні значення не будуть записані без звичайного підтвердження.',
            ],
            'fill_from_supplier_document' => [
                'basic_capability_actions',
                'Заповнення даних цього товару із PDF, документа або зображення постачальника буде доступне разом із AI-помічником.',
            ],
            'media_enhance' => [
                'media_pending_actions',
                'Покращення буде доступне для слабких вихідних зображень або коли потрібна свідома творча обробка.',
            ],
            'media_remove_background' => [
                'media_pending_actions',
                'Автоматичне видалення або заміна фону буде підключено окремо.',
            ],
            'media_prepare_channel' => [
                'media_pending_actions',
                'Підготовка формату, розміру, фону та супровідних даних під вимоги конкретного каналу буде підключена окремо.',
            ],
            'enrich_characteristics_from_file' => [
                'characteristics_pending_actions',
                'Автоматичне перенесення характеристик із PDF, документа або зображення постачальника буде підключено разом із AI-помічником.',
            ],
            'seo_keywords' => [
                'seo_pending_actions',
                'Пошук і підбір ключових слів буде доступний після підключення фінального SEO-модуля.',
            ],
            'seo_ai_description' => [
                'seo_pending_actions',
                'AI зможе підготувати опис для перевірки перед збереженням після підключення фінального модуля.',
            ],
            'seo_performance' => [
                'seo_pending_actions',
                'Аналіз даних Google Search Console, Merchant Center і маркетплейсів буде підключено окремим фінальним етапом.',
            ],
            'product_associations' => [
                'channel_capability_actions',
                'Редагування пов’язаних, рекомендованих і супутніх товарів для Magento буде підключено окремо.',
            ],
        ];

        $forbidden = [
            'runtime',
            'mapping',
            'pipeline',
            'pixel-transform',
            'destination profile',
            'metadata',
            'evidence',
            'proposals',
            'keyword provider',
            'content proposal',
            'performance agent',
            'ProductAssociation',
            'merchant editor',
            'SEO workflow',
            'AI enrichment',
        ];

        foreach ($pendingActions as $name => [$component, $modalDescription]) {
            $livewire = Livewire::actingAs($this->admin)
                ->test(EditProduct::class, ['record' => $product->getRouteKey()])
                ->mountAction(TestAction::make($name)->schemaComponent($component))
                ->assertActionMounted(TestAction::make($name)->schemaComponent($component))
                ->assertMountedActionModalSee('Чекає на підключення')
                ->assertMountedActionModalSee($modalDescription);

            foreach ($forbidden as $term) {
                $livewire->assertDontSee($term, false);
            }
        }
    }

    #[Test]
    public function seo_fields_are_saved_for_master_owned_product_and_ignored_for_source_owned_product(): void
    {
        $masterOwned = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'SEO-SAVE-MASTER-001',
            'name' => 'SEO save master product',
            'description' => '<p>Description</p>',
            'meta_title' => 'Keep title',
            'meta_description' => 'Keep description',
            'url' => 'https://example.test/keep',
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $masterOwned->id,
            'onec_guid' => null,
            'sku' => 'SEO-SAVE-MASTER-001',
            'attributes' => [],
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $masterOwned->getRouteKey()])
            ->fillForm([
                'name' => 'SEO save master product updated',
                'meta_title' => 'New title',
                'meta_description' => 'New description',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $masterFresh = $masterOwned->fresh();
        $this->assertSame('SEO save master product updated', $masterFresh->name);
        $this->assertSame('New title', $masterFresh->meta_title);
        $this->assertSame('New description', $masterFresh->meta_description);
        $this->assertSame('https://example.test/keep', $masterFresh->url);

        $sourceOwned = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SEO-SAVE-1C-001',
            'name' => 'SEO source owned product',
            'meta_title' => '1C SEO title',
            'meta_description' => '1C SEO description',
            'url' => 'https://example.test/1c',
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $sourceOwned->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SEO-SAVE-1C-001',
            'attributes' => [],
            'is_active' => true,
        ]);

        $beforeSourceSeo = $sourceOwned->fresh()->only(['meta_title', 'meta_description']);

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $sourceOwned->getRouteKey()])
            ->assertFormFieldIsDisabled('meta_title')
            ->assertFormFieldIsDisabled('meta_description')
            ->call('save')
            ->assertHasNoFormErrors();

        $sourceFresh = $sourceOwned->fresh();
        $this->assertSame($beforeSourceSeo['meta_title'], $sourceFresh->meta_title);
        $this->assertSame($beforeSourceSeo['meta_description'], $sourceFresh->meta_description);
    }

    #[Test]
    public function basic_quality_is_informational_and_tracks_only_visible_master_signals(): void
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => null,
            'name' => 'Draft product',
            'brand_id' => null,
            'description' => '<p>Draft description</p>',
            'images' => [],
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => null,
            'attributes' => [],
            'is_active' => true,
        ]);

        $summary = app(ProductWorkspaceSummaryService::class)->basicCompleteness($product);

        $this->assertSame(2, $summary['filled']);
        $this->assertSame(5, $summary['total']);
        $this->assertSame(40, $summary['percentage']);
        $this->assertSame(['Категорія', 'Бренд', 'Медіа'], $summary['missing']);
    }

    #[Test]
    public function workspace_characteristic_groups_show_real_governed_completeness_and_missing_field_labels(): void
    {
        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'workspace-test-type',
            'localized_labels' => ['uk' => 'Тестовий тип'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'materials',
            'localized_labels' => ['uk' => 'Матеріали'],
            'status' => 'active',
        ]);
        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'attribute_group_id' => $group->id,
            'sort_order' => 100,
            'is_optional' => false,
            'default_active' => true,
        ]);
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'fabric',
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Тканина'],
            'validation_rules' => null,
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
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
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => null,
            'name' => 'Structured product',
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => null,
            'attributes' => [],
            'is_active' => true,
        ]);

        $missing = app(ProductWorkspaceSummaryService::class)->attributeGroups($product);

        $this->assertSame('Матеріали', $missing[0]['label']);
        $this->assertSame(0, $missing[0]['filled']);
        $this->assertSame(1, $missing[0]['required']);
        $this->assertSame(0, $missing[0]['percentage']);
        $this->assertSame(['Тканина'], $missing[0]['missing']);

        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'cotton',
        ]);

        $complete = app(ProductWorkspaceSummaryService::class)->attributeGroups($product);

        $this->assertSame(1, $complete[0]['filled']);
        $this->assertSame(100, $complete[0]['percentage']);
        $this->assertSame([], $complete[0]['missing']);

        $groupPlacement->update(['is_optional' => true]);
        $this->grantWorkspacePermission(WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE);

        $characteristicActions = Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertActionVisible(TestAction::make('edit_product_fields')->schemaComponent('product_characteristics_actions'))
            ->assertActionVisible(TestAction::make('optional_groups')->schemaComponent('product_characteristics_actions'))
            ->mountAction(TestAction::make('edit_product_fields')->schemaComponent('product_characteristics_actions'))
            ->assertActionMounted(TestAction::make('edit_product_fields')->schemaComponent('product_characteristics_actions'))
            ->unmountAction()
            ->mountAction(TestAction::make('optional_groups')->schemaComponent('product_characteristics_actions'))
            ->assertActionMounted(TestAction::make('optional_groups')->schemaComponent('product_characteristics_actions'));

        $characteristicActions->unmountAction();
    }

    #[Test]
    public function contextual_product_type_action_uses_governed_mutation_service(): void
    {
        $this->grantWorkspacePermission(WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => null,
            'name' => 'Type change product',
            'is_active' => true,
        ]);
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => null,
            'attributes' => [],
            'is_active' => true,
        ]);
        $target = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'alternate-type',
            'localized_labels' => ['uk' => 'Інший тип'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->callAction(
                TestAction::make('change_product_type')->schemaComponent('workspace_product_type'),
                ['product_type_id' => $target->id],
            )
            ->assertNotified();

        $this->assertSame((string) $target->id, (string) $product->fresh()->product_type_id);
    }

    #[Test]
    public function product_type_confirmation_rejects_structure_changes_after_reviewed_preview(): void
    {
        $this->grantWorkspacePermission(WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'STALE-PREVIEW-P',
            'name' => 'Stale preview product',
            'is_active' => true,
        ]);
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'STALE-PREVIEW-V',
            'attributes' => [],
            'is_active' => true,
        ]);
        $target = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'stale-preview-target',
            'localized_labels' => ['uk' => 'Цільовий тип'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->mountAction(TestAction::make('change_product_type')->schemaComponent('workspace_product_type'))
            ->setActionData(['product_type_id' => $target->id])
            ->assertActionDataSet(fn (array $data): bool => filled($data['reviewed_impact_token'] ?? null));

        $structure = app(ProductStructureMutationService::class);
        $group = $structure->createAttributeGroup(
            $this->admin,
            $this->workspace,
            'late-preview-group',
            ['uk' => 'Пізня група'],
        );
        $structure->putGroupPlacement(
            $this->admin,
            $this->workspace,
            $target,
            $group,
            100,
            false,
            true,
        );

        $component
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionNotMounted();

        $this->assertNotSame((string) $target->id, (string) $product->fresh()->product_type_id);
    }

    #[Test]
    public function variant_summary_keeps_a_single_internal_variant_visually_simple(): void
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => null,
            'name' => 'Simple product',
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => null,
            'attributes' => [],
            'is_active' => true,
        ]);

        $summary = app(ProductWorkspaceSummaryService::class)->variants($product);

        $this->assertSame(1, $summary['count']);
        $this->assertSame('Простий товар', $summary['label']);
        $this->assertSame([], $summary['skus']);
    }

    private function grantWorkspacePermission(string $code): void
    {
        $this->seed(WorkspaceRbacPermissionSeeder::class);

        $membership = WorkspaceUser::query()->firstOrCreate(
            [
                'workspace_id' => $this->workspace->id,
                'user_id' => $this->admin->id,
            ],
            ['is_active' => true],
        );
        $role = WorkspaceRole::query()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Workspace permission '.$code,
        ]);
        $permission = WorkspacePermission::query()->where('code', $code)->sole();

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
    }
}
