<?php

namespace Tests\Feature\Fields;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\MeasureOrigin;
use App\Enums\UserRole;
use App\Filament\Resources\FieldDefinitionResource\Livewire\FieldMeasurePanel;
use App\Filament\Resources\FieldDefinitionResource\Pages\ListFieldDefinitions;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Support\Fields\FieldAssignmentLevel;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class FieldMeasurePanelTest extends TestCase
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
    public function the_tabs_count_numbers_and_ask_only_where_the_unit_is_unknown(): void
    {
        $weight = $this->field('c_weight', 'Вага, кг');
        $width = $this->field('c_width', 'Ширина шасі');
        $wheels = $this->field('c_wheels', 'Кількість коліс');
        $cable = $this->field('c_max_load', 'Навантаження, кг', isSafety: true);
        $text = $this->field('c_note', 'Примітка', AttributeDataType::Text);

        $this->assertSame(
            [MeasureOrigin::Label, MeasureOrigin::Missing, MeasureOrigin::NotNeeded, null],
            [$weight->measureOrigin(), $width->measureOrigin(), $wheels->measureOrigin(), $text->measureOrigin()],
        );
        Livewire::test(ListFieldDefinitions::class)
            ->assertCanSeeTableRecords([$weight, $text])
            ->set('activeTab', 'missing')->assertCanSeeTableRecords([$width])->assertCanNotSeeTableRecords([$weight, $wheels, $text])
            ->set('activeTab', 'safety')->assertCanSeeTableRecords([$cable])->assertCanNotSeeTableRecords([$weight])
            ->set('activeTab', 'numbers')->assertCanSeeTableRecords([$weight, $width, $wheels])->assertCanNotSeeTableRecords([$text])
            ->call('openMeasure', $weight->id)->assertDispatched('field-measure-open', fieldId: $weight->id)
            ->mountAction('units')->assertMountedActionModalSee('мА·год');
        // A link from the card of a field opens its unit.
        Livewire::withQueryParams(['field' => $width->id])->test(ListFieldDefinitions::class)->assertSet('activeTab', 'numbers')->assertSee('Можливо, це');
    }

    #[Test]
    public function a_unit_is_chosen_beside_the_list_and_the_next_unknown_one_opens(): void
    {
        $width = $this->field('c_a_width', 'Ширина шасі');
        $noise = $this->field('c_b_noise', 'Рівень шуму');

        Livewire::test(FieldMeasurePanel::class, ['queue' => [$width->id, $noise->id]])
            ->assertSet('fieldId', $width->id)
            ->assertSee('Можливо, це')
            ->call('choose', 'cm')
            ->assertSet('data.unit', 'cm')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('field-measure-saved')
            ->assertSet('fieldId', $noise->id)
            ->fillForm(['unit' => MeasureUnits::NONE])
            ->call('save')
            ->assertSet('fieldId', $noise->id);

        $this->assertSame('cm', $width->refresh()->measureUnit());
        $this->assertSame([null, MeasureOrigin::NotNeeded], [$noise->refresh()->measureUnit(), $noise->measureOrigin()]);
    }

    #[Test]
    public function the_example_follows_the_unit_the_tolerance_and_safety(): void
    {
        $weight = $this->field('c_weight', 'Вага, кг');

        Livewire::test(FieldMeasurePanel::class, ['fieldId' => $weight->id, 'queue' => [$weight->id]])
            ->assertSet('first', '7')->assertSet('second', '7000')->assertSet('secondUnit', 'g')
            ->assertSee('Однакові значення')
            ->set('second', '7 070')
            ->assertSee('Числа різні')
            ->fillForm(['tolerance_percent' => 1])
            ->assertSee('Однакові в межах допуску')
            ->fillForm(['is_safety' => true])
            ->assertFormFieldDisabled('tolerance_percent')
            ->assertSee('Числа різні')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame([0.0, true], [$weight->refresh()->tolerance_percent, $weight->is_safety]);

        Livewire::test(FieldMeasurePanel::class, ['fieldId' => $weight->id, 'queue' => [$weight->id]])
            ->fillForm(['is_safety' => false, 'tolerance_percent' => 101])
            ->call('save')
            ->assertHasFormErrors(['tolerance_percent']);
    }

    #[Test]
    public function words_of_another_measure_are_kept_with_the_field(): void
    {
        $weight = $this->field('c_weight', 'Вага, кг');

        Livewire::test(FieldMeasurePanel::class, ['fieldId' => $weight->id, 'queue' => [$weight->id]])
            ->fillForm(['other_measures' => ['люлька', 'carrycot']])->call('save')->assertHasNoErrors();
        $this->assertSame(['люлька', 'carrycot'], $weight->refresh()->other_measures);

        Livewire::test(FieldMeasurePanel::class, ['fieldId' => $weight->id, 'queue' => [$weight->id]])
            ->assertSchemaStateSet(['other_measures' => ['люлька', 'carrycot']])
            ->fillForm(['other_measures' => []])->call('save')->assertHasNoErrors();
        $this->assertNull($weight->refresh()->other_measures);
    }

    #[Test]
    public function another_unit_of_filled_numbers_needs_the_word_of_a_person(): void
    {
        $weight = $this->field('c_weight', 'Вага, кг');
        $product = Product::query()->create(['workspace_id' => $this->workspace->id, 'sku' => 'B2BTEST-1', 'name' => 'Товар']);
        ProductFieldValue::query()->create([
            'workspace_id' => $this->workspace->id, 'product_id' => $product->id,
            'field_binding_id' => $weight->fieldBindings()->sole()->id, 'value_num' => 12.1,
        ]);

        $panel = Livewire::test(FieldMeasurePanel::class, ['fieldId' => $weight->id, 'queue' => [$weight->id]])
            ->assertFormFieldHidden('unit_confirmed')
            ->fillForm(['unit' => 'g'])
            ->assertFormFieldVisible('unit_confirmed')
            ->call('save')
            ->assertHasErrors(['data.unit_confirmed']);
        $this->assertSame('kg', $weight->refresh()->measureUnit());

        $panel->fillForm(['unit_confirmed' => true])->call('save')->assertHasNoErrors();
        $this->assertSame('g', $weight->refresh()->measureUnit());
        $this->assertEquals(12.1, ProductFieldValue::query()->sole()->value_num);
    }

    #[Test]
    public function the_first_unit_of_filled_numbers_needs_it_too(): void
    {
        $width = $this->field('c_width', 'Ширина шасі');
        $product = Product::query()->create(['workspace_id' => $this->workspace->id, 'sku' => 'B2BTEST-1', 'name' => 'Товар']);
        ProductFieldValue::query()->create([
            'workspace_id' => $this->workspace->id, 'product_id' => $product->id,
            'field_binding_id' => $width->fieldBindings()->sole()->id, 'value_num' => 60,
        ]);

        $panel = Livewire::test(FieldMeasurePanel::class, ['queue' => [$width->id]])
            ->assertFormFieldHidden('unit_confirmed')
            ->call('choose', 'cm')
            ->assertSee('12 стане 12 см')
            ->call('save')
            ->assertHasErrors(['data.unit_confirmed']);
        $this->assertNull($width->refresh()->measureUnit());

        $panel->fillForm(['unit_confirmed' => true])->call('save')->assertHasNoErrors();
        $this->assertSame('cm', $width->refresh()->measureUnit());
    }

    #[Test]
    public function the_arrows_follow_the_list_as_it_is_shown(): void
    {
        $fields = [];
        foreach (['c_aa' => 'Вага, кг', 'c_bb' => 'Довжина, м', 'c_cc' => 'Маса, г'] as $code => $label) {
            $fields[$code] = $this->field($code, $label, isSafety: $code !== 'c_bb')->id;
        }
        $queue = function (Testable $list): array {
            return (new ReflectionMethod(ListFieldDefinitions::class, 'measuredFields'))->invoke($list->instance());
        };
        $list = Livewire::test(ListFieldDefinitions::class)->set('activeTab', 'safety');
        $this->assertSame([$fields['c_aa'], $fields['c_cc']], $queue($list));
        $this->assertSame([$fields['c_cc']], $queue($list->searchTable('Маса')));
        $this->assertSame([$fields['c_bb']], $queue($list->set('activeTab', 'numbers')->searchTable('Довжина')));

        Livewire::test(FieldMeasurePanel::class, ['queue' => [$fields['c_aa'], $fields['c_cc']]])
            ->assertSet('fieldId', $fields['c_aa'])->assertSee('1 з 2')
            ->call('step', 1)->assertSet('fieldId', $fields['c_cc'])->assertSee('2 з 2')
            ->call('step', 1)->assertSet('fieldId', $fields['c_aa'])
            ->call('step', -1)->assertSet('fieldId', $fields['c_cc'])
            ->call('close')->assertSet('fieldId', null);
    }

    #[Test]
    public function without_the_right_nothing_is_changed(): void
    {
        $weight = $this->field('c_weight', 'Вага, кг');
        $other = User::factory()->create();

        $this->expectException(AuthorizationException::class);
        app(FieldDefinitionMutationService::class)->setMeasure($other, $this->workspace, $weight, 'g', 0, false);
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

    private function field(string $code, string $label, AttributeDataType $type = AttributeDataType::Decimal, bool $isSafety = false): FieldDefinition
    {
        return app(FieldDefinitionMutationService::class)->create($this->manager, $this->workspace, new CreateFieldData(
            scope: AttributeScope::WorkspaceCustom, code: $code, localizedLabels: ['uk' => $label], dataType: $type,
            assignmentLevel: FieldAssignmentLevel::Product, fieldGroup: 'characteristics', productTypeId: null,
            confirmDistinctField: true, isSafety: $isSafety,
        ));
    }
}
