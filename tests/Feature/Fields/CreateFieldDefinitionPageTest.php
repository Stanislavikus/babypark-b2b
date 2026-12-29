<?php

namespace Tests\Feature\Fields;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\UserRole;
use App\Filament\Resources\FieldDefinitionResource\Pages\CreateFieldDefinition;
use App\Filament\Resources\FieldDefinitionResource\Pages\EditFieldDefinition;
use App\Models\FieldDefinition;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Support\Fields\FieldAssignmentLevel;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class CreateFieldDefinitionPageTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);

        $this->workspace = $this->defaultWorkspace();
        $this->manager = $this->structureManager($this->workspace);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->manager);
    }

    #[Test]
    public function create_form_surfaces_duplicate_code_validation_error(): void
    {
        app(FieldDefinitionMutationService::class)->create(
            $this->manager,
            $this->workspace,
            new CreateFieldData(
                scope: AttributeScope::WorkspaceCustom,
                code: 'c_livewire_dup',
                localizedLabels: ['uk' => 'Існуюче поле'],
                dataType: AttributeDataType::Text,
                assignmentLevel: FieldAssignmentLevel::Product,
                fieldGroup: 'characteristics',
                productTypeId: null,
                confirmDistinctField: true,
            ),
        );

        Livewire::test(CreateFieldDefinition::class)
            ->fillForm($this->validFormOverrides([
                'code' => 'c_livewire_dup',
                'localized_labels' => ['uk' => 'Інша назва'],
            ]))
            ->call('create')
            ->assertHasFormErrors(['code']);
    }

    #[Test]
    public function create_form_surfaces_similar_title_confirmation_error(): void
    {
        app(FieldDefinitionMutationService::class)->create(
            $this->manager,
            $this->workspace,
            new CreateFieldData(
                scope: AttributeScope::WorkspaceCustom,
                code: 'c_livewire_similar_base',
                localizedLabels: ['uk' => 'Основний колір'],
                dataType: AttributeDataType::Text,
                assignmentLevel: FieldAssignmentLevel::Product,
                fieldGroup: 'characteristics',
                productTypeId: null,
                confirmDistinctField: true,
            ),
        );

        Livewire::test(CreateFieldDefinition::class)
            ->fillForm($this->validFormOverrides([
                'code' => 'c_livewire_similar_new',
                'localized_labels' => ['uk' => 'Основний коліра'],
                'confirm_distinct_field' => false,
            ]))
            ->call('create')
            ->assertHasFormErrors(['confirm_distinct_field']);
    }

    #[Test]
    public function create_form_succeeds_when_similar_title_is_confirmed(): void
    {
        app(FieldDefinitionMutationService::class)->create(
            $this->manager,
            $this->workspace,
            new CreateFieldData(
                scope: AttributeScope::WorkspaceCustom,
                code: 'c_livewire_similar_ok_base',
                localizedLabels: ['uk' => 'Основний відтінок'],
                dataType: AttributeDataType::Text,
                assignmentLevel: FieldAssignmentLevel::Product,
                fieldGroup: 'characteristics',
                productTypeId: null,
                confirmDistinctField: true,
            ),
        );

        Livewire::test(CreateFieldDefinition::class)
            ->fillForm($this->validFormOverrides([
                'code' => 'c_livewire_similar_ok_new',
                'localized_labels' => ['uk' => 'Основний відтінка'],
                'confirm_distinct_field' => true,
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(
            FieldDefinition::query()->where('code', 'c_livewire_similar_ok_new')->exists(),
        );
    }

    #[Test]
    public function a_number_gets_its_unit_and_tolerance_and_safety_takes_the_tolerance_away(): void
    {
        Livewire::test(CreateFieldDefinition::class)
            ->fillForm($this->validFormOverrides(['data_type' => 'text']))
            ->assertFormFieldHidden('unit')
            ->fillForm($this->validFormOverrides(['data_type' => 'decimal']))
            ->assertFormFieldVisible('unit')
            ->assertSchemaStateSet(['tolerance_percent' => 0, 'is_safety' => false])
            ->fillForm(['unit' => 'kg', 'tolerance_percent' => 2.5])
            ->call('create')
            ->assertHasNoFormErrors();

        $field = FieldDefinition::query()->where('code', 'c_livewire_default')->sole();
        $this->assertSame(['kg', 2.5, false], [$field->unit, $field->tolerance_percent, $field->is_safety]);

        Livewire::test(EditFieldDefinition::class, ['record' => $field->getRouteKey()])
            ->assertSchemaStateSet(['unit' => 'kg', 'tolerance_percent' => 2.5])
            ->fillForm(['unit' => 'g', 'is_safety' => true])
            ->assertFormFieldDisabled('tolerance_percent')
            ->call('save')
            ->assertHasNoFormErrors();
        $field->refresh();
        $this->assertSame(['g', 0.0, true], [$field->unit, $field->tolerance_percent, $field->is_safety]);

        Livewire::test(EditFieldDefinition::class, ['record' => $field->getRouteKey()])
            ->fillForm(['is_safety' => false, 'tolerance_percent' => 101])
            ->call('save')
            ->assertHasFormErrors(['tolerance_percent']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validFormOverrides(array $overrides): array
    {
        return array_replace_recursive([
            'localized_labels' => ['uk' => 'Тестове поле'],
            'code' => 'c_livewire_default',
            'data_type' => 'text',
            'assignment_level' => 'product',
            'field_group' => 'characteristics',
            'scope' => AttributeScope::WorkspaceCustom->value,
            'confirm_distinct_field' => true,
        ], $overrides);
    }

    private function structureManager(Workspace $workspace): User
    {
        $user = User::factory()->create([
            'role' => UserRole::Manager,
            'is_active' => true,
        ]);
        $membership = $this->makeWorkspaceMembership($workspace, $user);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Create field wizard',
            [WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE],
        );
        $this->assignRoleToMembership($membership, $role);

        return $user;
    }
}
