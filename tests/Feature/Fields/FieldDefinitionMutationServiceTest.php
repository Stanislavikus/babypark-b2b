<?php

namespace Tests\Feature\Fields;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Resources\FieldDefinitionResource;
use App\Filament\Resources\FieldDefinitionResource\Pages\CreateFieldDefinition;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductVariant;
use App\Models\ProductVariantAxis;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceImportAlias;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Support\Catalog\Exceptions\ProductVariantStructureException;
use App\Support\Fields\FieldAssignmentLevel;
use App\Support\Fields\FieldDefinitionCodeGenerator;
use App\Support\Sync\Exceptions\FieldDefinitionReferencedByFieldMappingException;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class FieldDefinitionMutationServiceTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function platform_owner_creates_platform_library_field_visible_in_second_workspace(): void
    {
        [$w1, $w2] = $this->twoWorkspaces();
        $owner = $this->platformOwnerUser();
        $this->setWorkspaceContext($w1);

        $definition = app(FieldDefinitionMutationService::class)->create(
            $owner,
            $w1,
            $this->payload(scope: AttributeScope::PlatformLibrary, code: 'library_test_length', labels: ['uk' => 'Довжина тесту']),
        );

        $this->assertNull($definition->workspace_id);
        $this->assertSame(AttributeScope::PlatformLibrary, $definition->scope);
        $this->assertSame('library_test_length', $definition->code);

        $this->setWorkspaceContext($w2);
        $this->assertTrue(FieldDefinition::query()->whereKey($definition->id)->exists());
    }

    #[Test]
    public function structure_manager_creates_workspace_custom_field_not_visible_in_other_workspace(): void
    {
        [$w1, $w2] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);

        $definition = app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_w1_custom_only', labels: ['uk' => 'Лише W1']),
        );

        $this->assertSame((string) $w1->id, (string) $definition->workspace_id);
        $this->assertSame(AttributeScope::WorkspaceCustom, $definition->scope);

        $this->setWorkspaceContext($w2);
        $this->assertFalse(FieldDefinition::query()->whereKey($definition->id)->exists());
    }

    #[Test]
    public function manager_cannot_forge_platform_library_scope(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);

        $this->expectException(AuthorizationException::class);
        app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(scope: AttributeScope::PlatformLibrary, code: 'forged_global', labels: ['uk' => 'Підробка']),
        );
    }

    #[Test]
    public function user_without_permission_is_denied_by_service_and_filament_create(): void
    {
        [$w1] = $this->twoWorkspaces();
        $user = User::factory()->create(['role' => UserRole::Manager, 'is_active' => true]);
        $this->makeWorkspaceMembership($w1, $user);
        $this->setWorkspaceContext($w1);
        $this->actingAs($user);

        $this->expectException(AuthorizationException::class);
        app(FieldDefinitionMutationService::class)->create(
            $user,
            $w1,
            $this->payload(code: 'c_denied', labels: ['uk' => 'Заборонено']),
        );
    }

    #[Test]
    public function without_structure_rights_a_field_is_not_created_and_its_card_is_only_read(): void
    {
        [$w1] = $this->twoWorkspaces();
        $user = User::factory()->create(['role' => UserRole::Manager, 'is_active' => true]);
        $this->makeWorkspaceMembership($w1, $user);
        $this->setWorkspaceContext($w1);
        $this->actingAs($user);

        $this->assertFalse(FieldDefinitionResource::getCreateAuthorizationResponse()->allowed());

        $global = $this->existingGlobalField();

        $this->get(FieldDefinitionResource::getUrl('create'))->assertForbidden();
        // The old address leads to the one card of a field, which is closed for changes.
        $this->get(FieldDefinitionResource::getUrl('edit', ['record' => $global]))->assertRedirect(FieldDefinitionResource::getUrl('index', ['field' => $global]));
        $this->assertFalse(CreateFieldDefinition::canAccess());
        $this->assertFalse(FieldDefinitionResource::getEditAuthorizationResponse($global)->allowed());
    }

    #[Test]
    public function company_manager_cannot_edit_global_field_but_platform_owner_can(): void
    {
        [$w1] = $this->twoWorkspaces();
        $global = $this->existingGlobalField();
        $manager = $this->structureManager($w1);
        $owner = $this->platformOwnerUser();

        $this->setWorkspaceContext($w1);
        $this->actingAs($manager);
        $this->assertFalse(FieldDefinitionResource::canEditRecord($global));

        $this->actingAs($owner);
        $this->assertTrue(FieldDefinitionResource::canEditRecord($global));
    }

    #[Test]
    public function duplicate_guards_block_code_title_alias_canonical_and_archived(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);

        app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_dup_base', labels: ['uk' => 'Унікальна назва']),
        );

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'c_dup_base', labels: ['uk' => 'Інша']),
            );
            $this->fail('Expected duplicate code rejection');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'c_other_code', labels: ['uk' => '  унікальна   назва ']),
            );
            $this->fail('Expected duplicate title rejection');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('localized_labels.uk', $exception->errors());
        }

        $binding = FieldBinding::withoutWorkspaceScope()->whereHas(
            'fieldDefinition',
            fn ($q) => $q->where('code', 'c_dup_base'),
        )->first();
        $this->assertNotNull($binding);

        WorkspaceImportAlias::query()->create([
            'workspace_id' => $w1->id,
            'field_binding_id' => $binding->id,
            'alias_name' => 'Мій аліас',
            'source' => 'test',
        ]);

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'c_new_alias', labels: ['uk' => 'Мій аліас']),
            );
            $this->fail('Expected import alias collision');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('localized_labels.uk', $exception->errors());
        }

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'color', labels: ['uk' => 'Інше']),
            );
            $this->fail('Expected canonical code block');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'c_kolir_try', labels: ['uk' => 'Колір']),
            );
            $this->fail('Expected canonical title block');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('localized_labels.uk', $exception->errors());
        }

        FieldDefinition::withoutWorkspaceScope()->where('code', 'c_dup_base')->update([
            'status' => AttributeStatus::Archived,
        ]);

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'c_dup_base', labels: ['uk' => 'Нова']),
            );
            $this->fail('Expected archived field block');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }
    }

    #[Test]
    public function invalid_code_prefixes_are_rejected_for_scope(): void
    {
        [$w1] = $this->twoWorkspaces();
        $owner = $this->platformOwnerUser();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);

        try {
            app(FieldDefinitionMutationService::class)->create(
                $owner,
                $w1,
                $this->payload(scope: AttributeScope::PlatformLibrary, code: 'c_library_bad', labels: ['uk' => 'Поганий код']),
            );
            $this->fail('Expected platform library code to reject c_ prefix');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'no_prefix', labels: ['uk' => 'Без префікса']),
            );
            $this->fail('Expected workspace custom code to require c_ prefix');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }
    }

    #[Test]
    public function w2_title_does_not_block_creation_in_w1(): void
    {
        [$w1, $w2] = $this->twoWorkspaces();
        $m1 = $this->structureManager($w1);
        $m2 = $this->structureManager($w2);

        $this->setWorkspaceContext($w2);
        app(FieldDefinitionMutationService::class)->create(
            $m2,
            $w2,
            $this->payload(code: 'c_w2_only_title', labels: ['uk' => 'Спільна назва']),
        );

        $this->setWorkspaceContext($w1);
        $created = app(FieldDefinitionMutationService::class)->create(
            $m1,
            $w1,
            $this->payload(code: 'c_w1_same_title', labels: ['uk' => 'Спільна назва']),
        );

        $this->assertSame('c_w1_same_title', $created->code);
    }

    #[Test]
    public function similar_title_requires_confirmation_checkbox(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);

        app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_primary_color', labels: ['uk' => 'Основний колір']),
        );

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'c_main_color', labels: ['uk' => 'Основний коліра'], confirmDistinct: false),
            );
            $this->fail('Expected soft duplicate warning');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('confirm_distinct_field', $exception->errors());
        }

        $confirmed = app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_main_color', labels: ['uk' => 'Основний коліра'], confirmDistinct: true),
        );

        $this->assertSame('c_main_color', $confirmed->code);
    }

    #[Test]
    public function race_on_same_code_returns_validation_error_not_server_error(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);

        app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_race_field', labels: ['uk' => 'Гонка']),
        );

        try {
            app(FieldDefinitionMutationService::class)->create(
                $manager,
                $w1,
                $this->payload(code: 'c_race_field', labels: ['uk' => 'Гонка 2'], confirmDistinct: true),
            );
            $this->fail('Expected validation error on race');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }
    }

    #[Test]
    public function code_generator_strips_literal_c_prefix_only_for_workspace_custom(): void
    {
        $this->assertSame(
            'c_chokhol',
            FieldDefinitionCodeGenerator::suggestFromUkTitle('Чохол', AttributeScope::WorkspaceCustom),
        );
        $this->assertSame(
            'c_cable_length',
            FieldDefinitionCodeGenerator::suggestFromUkTitle('Cable length', AttributeScope::WorkspaceCustom),
        );
        $this->assertSame(
            'c_test',
            FieldDefinitionCodeGenerator::suggestFromUkTitle('c_Test', AttributeScope::WorkspaceCustom),
        );
        $this->assertSame(
            'chokhol',
            FieldDefinitionCodeGenerator::suggestFromUkTitle('Чохол', AttributeScope::PlatformLibrary),
        );
    }

    #[Test]
    public function explicit_product_type_placement_creates_product_type_field_placement(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);
        $type = ProductType::withoutWorkspaceScope()->where('workspace_id', $w1->id)->where('is_default', true)->sole();
        $revisionBefore = (int) $type->structure_revision;

        $definition = app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(
                code: 'c_placed_field',
                labels: ['uk' => 'Розміщене поле'],
                productTypeId: (string) $type->id,
            ),
        );

        $bindingId = $definition->fieldBindings->first()?->id;
        $this->assertNotNull($bindingId);
        $this->assertDatabaseHas('product_type_field_placements', [
            'workspace_id' => $w1->id,
            'product_type_id' => $type->id,
            'field_binding_id' => $bindingId,
        ]);
        $this->assertGreaterThan($revisionBefore, (int) $type->fresh()->structure_revision);
    }

    #[Test]
    public function platform_owner_without_structure_permission_bumps_product_type_revision_on_placement(): void
    {
        [$w1] = $this->twoWorkspaces();
        $owner = $this->platformOwnerUser();
        $this->setWorkspaceContext($w1);
        $type = ProductType::withoutWorkspaceScope()->where('workspace_id', $w1->id)->where('is_default', true)->sole();
        $revisionBefore = (int) $type->structure_revision;

        app(FieldDefinitionMutationService::class)->create(
            $owner,
            $w1,
            $this->payload(
                code: 'c_owner_placed_revision',
                labels: ['uk' => 'Поле власника платформи'],
                productTypeId: (string) $type->id,
            ),
        );

        $this->assertGreaterThan($revisionBefore, (int) $type->fresh()->structure_revision);
    }

    #[Test]
    public function without_product_type_placement_row_field_is_not_on_type_layout(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);
        $type = ProductType::withoutWorkspaceScope()->where('workspace_id', $w1->id)->where('is_default', true)->sole();

        $definition = app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_unplaced_field', labels: ['uk' => 'Без розміщення']),
        );

        $bindingId = $definition->fieldBindings->first()?->id;
        ProductTypeFieldPlacement::withoutWorkspaceScope()
            ->where('field_binding_id', $bindingId)
            ->delete();

        $this->assertDatabaseMissing('product_type_field_placements', [
            'product_type_id' => $type->id,
            'field_binding_id' => $bindingId,
        ]);
    }

    #[Test]
    public function archive_keeps_values_and_blocks_axis_and_mapping_usage(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);

        $definition = app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_archive_me', labels: ['uk' => 'Архів']),
        );
        $binding = $definition->fieldBindings->first();
        $this->assertNotNull($binding);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $w1->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'ARCH-1',
            'name' => 'Archive product',
            'is_active' => true,
        ]);

        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $w1->id,
            'product_id' => $product->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'Збережене',
        ]);

        app(FieldDefinitionMutationService::class)->archive($manager, $w1, $definition);

        $this->assertSame(AttributeStatus::Archived, $definition->fresh()->status);
        $this->assertDatabaseHas('product_field_values', [
            'field_binding_id' => $binding->id,
            'value_text' => 'Збережене',
        ]);

        $this->assertFalse(FieldDefinitionResource::getDeleteAuthorizationResponse($definition)->allowed());

        $axisProduct = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $w1->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'AXIS-1',
            'name' => 'Axis product',
            'is_active' => true,
        ]);
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $w1->id,
            'product_id' => $axisProduct->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'VAR-1',
            'is_active' => true,
        ]);

        $axisDefinition = app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_axis_block', labels: ['uk' => 'Вісь']),
        );
        $axisBinding = $axisDefinition->fieldBindings->first();
        ProductVariantAxis::withoutWorkspaceScope()->create([
            'workspace_id' => $w1->id,
            'product_id' => $axisProduct->id,
            'field_binding_id' => $axisBinding->id,
            'sort_order' => 0,
        ]);

        $this->expectException(ProductVariantStructureException::class);
        app(FieldDefinitionMutationService::class)->archive($manager, $w1, $axisDefinition);
    }

    #[Test]
    public function archive_blocks_when_field_mapping_exists(): void
    {
        [$w1] = $this->twoWorkspaces();
        $manager = $this->structureManager($w1);
        $this->setWorkspaceContext($w1);

        $definition = app(FieldDefinitionMutationService::class)->create(
            $manager,
            $w1,
            $this->payload(code: 'c_mapping_block', labels: ['uk' => 'Мапінг']),
        );
        $binding = $definition->fieldBindings->first();
        $this->seed(ConnectorFoundationSeeder::class);
        $account = $this->createConnectorAccount($w1);
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $w1->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Import->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'rev-'.Str::random(8),
        ]);

        FieldMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $w1->id,
            'sync_configuration_id' => $configuration->id,
            'field_binding_id' => $binding->id,
            'external_field_key' => 'ext_key',
        ]);

        $this->expectException(FieldDefinitionReferencedByFieldMappingException::class);
        app(FieldDefinitionMutationService::class)->archive($manager, $w1, $definition);
    }

    #[Test]
    public function tolerance_is_zero_until_a_person_sets_it_and_always_zero_for_safety(): void
    {
        $field = $this->numericField(['uk' => 'Ширина']);
        $this->assertSame(0.0, $field->automaticTolerancePercent());

        $field->update(['tolerance_percent' => 5]);
        $this->assertSame(5.0, $field->fresh()->automaticTolerancePercent());

        $field->update(['is_safety' => true, 'tolerance_percent' => 5]);
        $this->assertSame(0.0, $field->fresh()->tolerance_percent);
        $field->update(['tolerance_percent' => 3]);
        $this->assertSame(0.0, $field->fresh()->tolerance_percent);
    }

    #[Test]
    public function the_unit_is_the_chosen_one_then_the_one_of_the_column_then_the_one_of_the_label(): void
    {
        $field = $this->numericField(['uk' => 'Вага, кг']);
        $this->assertSame('kg', $field->measureUnit());
        $field->update(['unit' => 'g']);
        $this->assertSame('g', $field->fresh()->measureUnit());
        $this->assertNull($this->numericField(['uk' => 'Кількість коліс'])->measureUnit());

        $column = new FieldDefinition(['code' => 'net_weight', 'scope' => AttributeScope::System, 'data_type' => AttributeDataType::Decimal, 'localized_labels' => ['uk' => 'Вага нетто']]);
        $this->assertSame('kg', $column->measureUnit());

        $text = new FieldDefinition(['data_type' => AttributeDataType::Text, 'localized_labels' => ['uk' => 'Вага, кг']]);
        $this->assertNull($text->measureUnit());

        $this->expectException(\InvalidArgumentException::class);
        $field->update(['unit' => 'elephant']);
    }

    /** @param array<string, string> $labels */
    private function numericField(array $labels): FieldDefinition
    {
        return FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $this->twoWorkspaces()[0]->id,
            'code' => 'c_number_'.Str::lower(Str::random(6)),
            'data_type' => AttributeDataType::Decimal,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => $labels,
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);
    }

    private function payload(
        AttributeScope $scope = AttributeScope::WorkspaceCustom,
        string $code = 'c_test_field',
        array $labels = ['uk' => 'Тест'],
        bool $confirmDistinct = true,
        ?string $productTypeId = null,
    ): CreateFieldData {
        return new CreateFieldData(
            scope: $scope,
            code: $code,
            localizedLabels: $labels,
            dataType: AttributeDataType::Text,
            assignmentLevel: FieldAssignmentLevel::Product,
            fieldGroup: 'characteristics',
            productTypeId: $productTypeId,
            confirmDistinctField: $confirmDistinct,
        );
    }

    /**
     * @return array{0: Workspace, 1: Workspace}
     */
    private function twoWorkspaces(): array
    {
        Workspace::query()->update(['is_default' => false]);
        app(WorkspaceContext::class)->reset();

        $w1 = Workspace::query()->create(['name' => 'Workspace One', 'is_default' => true]);
        $w2 = Workspace::query()->create(['name' => 'Workspace Two', 'is_default' => false]);

        return [$w1, $w2];
    }

    private function platformOwnerUser(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'is_platform_owner' => true,
            'is_active' => true,
        ]);
    }

    private function structureManager(Workspace $workspace): User
    {
        $user = User::factory()->create(['role' => UserRole::Manager, 'is_active' => true]);
        $membership = $this->makeWorkspaceMembership($workspace, $user);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Field structure',
            [WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE],
        );
        $this->assignRoleToMembership($membership, $role);

        return $user;
    }

    private function existingGlobalField(): FieldDefinition
    {
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => null,
            'code' => 'global_auth_test',
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::PlatformLibrary,
            'localized_labels' => ['uk' => 'Глобальне тест'],
            'status' => AttributeStatus::Active,
            'is_localizable' => false,
            'is_multi_value' => false,
        ]);

        FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => null,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Dynamic,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => false, 'channels' => []],
            'sort_order' => 50,
            'status' => AttributeStatus::Active,
        ]);

        return $definition->fresh(['fieldBindings']);
    }

    private function setWorkspaceContext(Workspace $workspace): void
    {
        $context = app(WorkspaceContext::class);
        $reflection = new \ReflectionProperty(WorkspaceContext::class, 'current');
        $reflection->setAccessible(true);
        $reflection->setValue($context, $workspace);
    }
}
