<?php

namespace Tests\Feature\Fields;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\FieldOrigin;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Filament\Resources\FieldDefinitionResource\Livewire\FieldMeasurePanel;
use App\Filament\Resources\FieldDefinitionResource\Pages\ListFieldDefinitions;
use App\Models\ConnectorAccount;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\ConnectorSchemaSource;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorSchemaFieldClassificationProjector;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldCardService;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\SyncPreviewConfigurationSnapshotBuilder;
use App\Support\Fields\FieldAssignmentLevel;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

/** One card of a field: its name, its unit and the units of the channels, the same from the list and from the mapping. */
class FieldCardTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);
        $this->workspace = $this->defaultWorkspace();
        $this->manager = $this->user([WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE, WorkspacePermissions::VIEW_SYNC_MAPPINGS, WorkspacePermissions::MANAGE_SYNC_MAPPINGS, WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->manager);
    }

    #[Test]
    public function a_height_never_gets_kilograms(): void
    {
        $height = $this->field('c_height_folded', 'Висота у складеному вигляді, см');

        Livewire::test(FieldMeasurePanel::class, ['fieldId' => $height->id, 'queue' => [$height->id]])
            ->set('data.unit', 'kg')->call('save')->assertHasErrors(['data.unit']);
        $this->assertSame('cm', $height->refresh()->measureUnit());

        foreach ([
            fn () => app(FieldDefinitionMutationService::class)->setMeasure($this->manager, $this->workspace, $height, 'kg', 0, false),
            fn () => $this->field('c_height_open', 'Висота у розкладеному вигляді', 'kg'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A height got kilograms.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('unit', $exception->errors());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $height->update(['unit' => 'kg']);
    }

    #[Test]
    public function a_field_tells_how_it_appeared_and_where_it_goes_and_both_are_sorted(): void
    {
        $manual = $this->field('c_a_manual', 'Вага, кг');
        $height = $this->field('c_b_height', 'Висота, см');
        [$account] = $this->mapped($height, 'height');
        $height->update(['created_via' => FieldOrigin::Connector, 'created_by_connector_account_id' => $account->id]);
        $old = $this->field('c_c_old', 'Стара');
        $old->update(['created_via' => null]);

        $this->assertSame([FieldOrigin::Manual, FieldOrigin::Connector, FieldOrigin::Unknown], [$manual->origin(), $height->origin(), $old->origin()]);
        Livewire::test(ListFieldDefinitions::class)->filterTable('scope', AttributeScope::WorkspaceCustom->value)
            ->assertTableColumnStateSet('origin', $account->name, $height)
            ->assertTableColumnStateSet('channels', [$account->name], $height)
            ->assertTableColumnStateSet('channels', null, $manual)
            ->sortTable('origin')->assertCanSeeTableRecords([$height, $manual, $old], inOrder: true)
            ->sortTable('origin', 'desc')->assertCanSeeTableRecords([$old, $manual, $height], inOrder: true)
            ->sortTable('channels', 'desc')->assertCanSeeTableRecords([$height], inOrder: true)
            ->filterTable('origin', 'unknown')->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$height, $manual])
            ->resetTableFilters()->filterTable('channel', $account->id)->assertCanSeeTableRecords([$height])->assertCanNotSeeTableRecords([$manual])
            ->filterTable('channel', 'none')->assertCanSeeTableRecords([$manual])->assertCanNotSeeTableRecords([$height])
            ->call('openMeasure', $height->id)->assertDispatched('field-measure-open', fieldId: $height->id);
    }

    #[Test]
    public function the_name_is_changed_in_the_card_and_repeats_no_other_field(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        $this->field('c_width', 'Ширина, см');

        $card = Livewire::test(FieldMeasurePanel::class, ['fieldId' => $height->id, 'queue' => [$height->id]])
            ->assertSchemaStateSet(['label' => 'Висота, см'])
            ->fillForm(['label' => 'Ширина, см'])->call('save')->assertHasErrors(['data.label']);
        $card->fillForm(['label' => 'Висота складеної, мм', 'bindings.product.is_filterable' => true, 'visibility.b2b' => true])->call('save')->assertHasNoErrors();
        $this->assertSame(['Висота складеної, мм', 'mm', 'c_height'], [$height->refresh()->localizedLabel(), $height->measureUnit(), $height->code]);
        $binding = $height->fieldBindings()->sole();
        $this->assertTrue($binding->is_filterable);
        $this->assertTrue($binding->visibility_settings['b2b']);
        $this->assertArrayHasKey('channels', $binding->visibility_settings);
    }

    #[Test]
    public function the_unit_of_a_channel_is_set_in_the_card_for_all_its_sets_and_recounts_what_is_sent(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        [$account, $configuration] = $this->mapped($height, 'height');
        $revision = $configuration->refresh()->configuration_revision;
        $row = md5($configuration->id.'|'.$height->fieldBindings()->sole()->id.'|height');

        $card = Livewire::test(FieldMeasurePanel::class, ['fieldId' => $height->id, 'queue' => [$height->id]])
            ->assertSee('Одиниця в '.$account->name)
            ->assertSee('Число передається без змін.')
            ->set("data.channels.{$row}", 'mm')
            ->assertSee('32 см у каталозі → 320 мм у каналі')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('mm', FieldMapping::query()->sole()->external_unit);
        $this->assertNotSame($revision, $converted = $configuration->refresh()->configuration_revision);
        $this->assertSame([['from' => 'cm', 'to' => 'mm']], array_column($this->sent($configuration), 'unit_conversion'));

        // The unit of the catalogue changes what is sent too, so what was checked before is checked again.
        $card->fillForm(['unit' => 'm'])->call('save')->assertHasNoErrors();
        $this->assertNotSame($converted, $configuration->refresh()->configuration_revision);

        // The unit of the shop is the one of the catalogue: nothing to recount, the revision is the first one.
        $card->fillForm(['unit' => null])->set("data.channels.{$row}", null)->call('save')->assertHasNoErrors();
        $this->assertSame($revision, $configuration->refresh()->configuration_revision);
        $this->assertSame([], array_column($this->sent($configuration), 'unit_conversion'));
    }

    #[Test]
    public function units_of_different_measures_are_not_saved_together(): void
    {
        $value = $this->field('c_value', 'Параметр', 'cm');
        [, $configuration] = $this->mapped($value, 'height');
        app(FieldMappingMutationService::class)->setExternalUnit($configuration->connectorAccount, $configuration->id, $value->fieldBindings()->sole()->id, 'height', 'mm');
        $row = md5($configuration->id.'|'.$value->fieldBindings()->sole()->id.'|height');

        // A confirmed unit allows only what it can be converted to. To measure something else, «no unit» is saved first.
        $card = $this->card($value)->set('data.unit', 'kg')->call('save')->assertHasErrors(['data.unit'])
            ->set('data.unit', MeasureUnits::NONE)->call('save')->assertHasNoErrors();
        $this->assertNull($value->refresh()->measureUnit());

        $card->set('data.unit', 'kg')->set("data.channels.{$row}", 'mm')->call('save');
        $card->assertHasErrors(["data.channels.{$row}"]);
        $this->assertSame(MeasureUnits::NONE, $value->refresh()->unit);
        $card->set("data.channels.{$row}", 'g')->call('save')->assertHasNoErrors();
        $this->assertSame(['kg', 'g'], [$value->refresh()->unit, FieldMapping::query()->sole()->external_unit]);
    }

    #[Test]
    public function a_new_mapping_takes_the_unit_the_attribute_states_itself(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        [, $configuration] = $this->mapped($height, 'height_mm');

        // Only a choice of a person is stored. What the attribute states is read anew each time.
        $this->assertNull(FieldMapping::query()->sole()->external_unit);
        $this->assertSame([['from' => 'cm', 'to' => 'mm']], array_column($this->sent($configuration), 'unit_conversion'));
    }

    #[Test]
    public function a_new_structure_of_the_shop_changes_only_units_nobody_chose(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        $folded = $this->field('c_folded', 'Висота у складеному вигляді');
        $width = $this->field('c_width', 'Ширина, см');
        [$account, $configuration] = $this->mapped($height, 'height', ['folded', 'width']);
        $units = app(FieldMappingMutationService::class);
        $units->confirm($account, $configuration->id, $folded->fieldBindings()->sole()->id, 'folded');
        $units->confirm($account, $configuration->id, $width->fieldBindings()->sole()->id, 'width');
        $units->setExternalUnit($account, $configuration->id, $width->fieldBindings()->sole()->id, 'width', 'm');
        $sent = fn (): array => collect($this->sent($configuration))->mapWithKeys(fn (array $row): array => [$row['external_field_key'] => $row['unit_conversion'] ?? null])->sortKeys()->all();
        $before = $configuration->refresh()->configuration_revision;
        $this->assertSame(['folded' => null, 'height' => null, 'width' => ['from' => 'cm', 'to' => 'm']], $sent());

        $this->relabel($account, ['folded' => 'Висота складеної, мм', 'height' => 'Висота, мм', 'width' => 'Ширина, мм']);

        $changed = ['folded' => ['from' => null, 'to' => 'mm'], 'height' => ['from' => 'cm', 'to' => 'mm'], 'width' => ['from' => 'cm', 'to' => 'm']];
        $this->assertSame($changed, $sent());
        $this->assertNotSame($before, $after = $configuration->refresh()->configuration_revision);

        // The same structure once more changes nothing.
        $this->relabel($account, ['folded' => 'Висота складеної, мм', 'height' => 'Висота, мм', 'width' => 'Ширина, мм'], 2);
        $this->assertSame([$changed, $after], [$sent(), $configuration->refresh()->configuration_revision]);
    }

    #[Test]
    public function an_older_mapping_dialog_does_not_undo_a_newer_unit(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        [$account, $configuration] = $this->mapped($height, 'height', ['width']);
        $binding = $height->fieldBindings()->sole()->id;
        $row = 'data.channels.'.md5($configuration->id.'|'.$binding.'|height');
        $open = fn (string $attribute, string $unit): Testable => Livewire::test(ManageSyncFieldMappings::class, ['account' => $account->id, 'configuration' => $configuration->id])
            ->mountAction('changeMapping', ['fieldBindingId' => $binding, 'externalFieldKey' => 'height', 'adobeProductAttributeSetId' => null])
            ->set('mountedActions.0.data.external_field_key', $attribute)->set('mountedActions.0.data.external_unit', $unit);
        $saved = fn (): array => array_values(FieldMapping::query()->sole()->only(['external_field_key', 'external_unit']));
        $error = 'mountedActions.0.data.external_unit';

        // The card first, then an older dialog.
        [$old, $another] = [$open('height', 'm'), $open('height', 'm')];
        $card = $this->card($height);
        $this->card($height)->set($row, 'mm')->call('save')->assertHasNoErrors();
        $old->callMountedAction()->assertHasErrors([$error])->assertMountedActionModalSee('Зараз збережено: мм.');
        $this->assertSame(['height', 'mm'], $saved());
        $old->callMountedAction()->assertHasNoErrors();
        $this->assertSame(['height', 'm'], $saved());

        // Two dialogs, and a dialog before an older card.
        $another->set($error, 'mm')->callMountedAction()->assertHasErrors([$error]);
        $card->set($row, 'mm')->call('save')->assertHasErrors([$row]);
        $this->assertSame(['height', 'm'], $saved());

        // The field got another measure while the dialog was open: neither the attribute nor the unit is saved.
        $moved = $open('width', 'mm');
        FieldMapping::query()->update(['external_unit' => null]);
        FieldDefinition::withoutWorkspaceScope()->whereKey($height->id)->update(['unit' => 'kg']);
        $moved->callMountedAction()->assertHasErrors([$error]);
        $this->assertSame(['height', null], $saved());
    }

    #[Test]
    public function whoever_may_map_but_not_change_fields_sets_only_the_unit_of_the_channel(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        [, $configuration] = $this->mapped($height, 'height');
        $row = md5($configuration->id.'|'.$height->fieldBindings()->sole()->id.'|height');
        $this->actingAs($this->user([WorkspacePermissions::MANAGE_SYNC_MAPPINGS]));

        Livewire::test(FieldMeasurePanel::class, ['fieldId' => $height->id, 'queue' => [$height->id]])
            ->assertFormFieldDisabled('label')->assertFormFieldDisabled('unit')
            ->set('data.label', 'Інша назва')->set('data.unit', 'mm')->set("data.channels.{$row}", 'm')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(['Висота, см', null, 'm'], [$height->refresh()->localizedLabel(), $height->unit, FieldMapping::query()->sole()->external_unit]);

        $this->actingAs($this->user([WorkspacePermissions::VIEW_SYNC_MAPPINGS]));
        Livewire::test(FieldMeasurePanel::class, ['fieldId' => $height->id, 'queue' => [$height->id]])
            ->assertDontSee('wire:click="save"', false)->call('save')->assertForbidden();
    }

    #[Test]
    public function the_mapping_of_a_channel_opens_the_same_card_and_asks_the_unit_at_once(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        $width = $this->field('c_width', 'Ширина, см');
        [$account, $configuration] = $this->mapped($height, 'height', ['width']);
        $binding = $width->fieldBindings()->sole();

        $page = Livewire::test(ManageSyncFieldMappings::class, ['account' => $account->id, 'configuration' => $configuration->id])
            ->mountAction('openField', ['fieldId' => $height->id])
            ->assertMountedActionModalSeeHtml('field-card-'.$height->id)
            ->unmountAction();
        $page->mountAction('addMapping')
            ->setActionData(['adobe_product_attribute_set_id' => 'global', 'field_binding_id' => $binding->id])
            ->setActionData(['external_field_key' => 'width'])
            ->setActionData(['external_unit' => 'mm'])
            ->assertMountedActionModalSee('32 см у каталозі → 320 мм у каналі')
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('mm', FieldMapping::query()->where('field_binding_id', $binding->id)->sole()->external_unit);
        $this->assertContains('см → мм', array_column($page->get('displayRows'), 'unit'));
    }

    #[Test]
    public function fields_and_mappings_that_existed_before_get_only_what_is_proven(): void
    {
        $manual = $this->field('c_manual', 'Висота, см');
        $magento = $this->field('c_from_shop', 'Ширина, см');
        FieldDefinition::withoutWorkspaceScope()->whereKey([$manual->id, $magento->id])->update(['created_via' => null]);
        FieldDefinition::withoutWorkspaceScope()->whereKey($magento->id)->update(['code' => 'mg_width_mm']);
        [, $configuration] = $this->mapped($magento, 'width_mm');
        $converting = $configuration->refresh()->configuration_revision;
        $configuration->forceFill(['configuration_revision' => 'before'])->save();

        $migration = require database_path('migrations/2026_12_31_170000_tell_where_a_field_comes_from.php');
        foreach (['tellOriginOfFields', 'checkConvertedNumbersAgain'] as $step) {
            (new \ReflectionMethod($migration, $step))->invoke($migration);
        }

        $this->assertSame([FieldOrigin::Unknown, FieldOrigin::Connector], [$manual->refresh()->origin(), $magento->refresh()->origin()]);
        $this->assertSame($converting, $configuration->refresh()->configuration_revision);
    }

    #[Test]
    public function a_new_unit_of_a_shared_field_makes_every_shop_check_again(): void
    {
        $width = FieldDefinition::withoutWorkspaceScope()->findOrFail($this->field('c_fold_gap', 'Ширина складки', 'cm')->id);
        [, $here] = $this->mapped($width, 'width_mm');
        $binding = $width->fieldBindings()->sole();
        $width->forceFill(['scope' => AttributeScope::PlatformLibrary, 'workspace_id' => null, 'code' => 'fold_gap'])->save();
        $binding->forceFill(['workspace_id' => null])->save();
        $other = Workspace::query()->create(['name' => 'Other shop', 'is_default' => false]);
        $account = $this->createConnectorAccount($other);
        $there = SyncConfiguration::withoutWorkspaceScope()->create([...$here->only(['data_domain', 'external_context', 'operational_state']), 'enabled_operations' => ['export'],
            'workspace_id' => $other->id, 'connector_account_id' => $account->id, 'configuration_revision' => 'before']);
        FieldMapping::withoutWorkspaceScope()->create(['workspace_id' => $other->id, 'sync_configuration_id' => $there->id, 'field_binding_id' => $binding->id, 'external_field_key' => 'width_mm', 'external_unit' => 'mm']);
        $this->manager->forceFill(['is_platform_owner' => true])->save();

        app(FieldCardService::class)->save($this->manager, $this->workspace, $width->refresh(), ['unit' => 'm'], ['unit' => 'cm']);

        $this->assertSame('m', $width->refresh()->unit);
        $this->assertNotSame('before', $there->refresh()->configuration_revision);
    }

    #[Test]
    public function a_known_unit_allows_only_units_it_can_be_converted_to(): void
    {
        // «Ширина» may be a length or the width of a picture, «вага» a mass or a density. The unit that is known settles it.
        foreach ([
            ['c_folded_height', 'Висота у складеному вигляді, см', 'mm', ['px', 'mp', 'kg']],
            ['c_child_limit', 'Максимальна вага дитини, кг', 'lb', ['g_m2', 'cm']],
            ['c_cable', 'Довжина кабелю, м', 'cm', ['px', 'kg']],
            ['c_photo_width', 'Ширина зображення, px', null, ['cm', 'mm']],
        ] as [$code, $label, $possible, $impossible]) {
            $field = $this->field($code, $label);
            $this->assertTrue($field->allowsUnit($possible), $label);
            foreach ($impossible as $unit) {
                $this->assertFalse($field->allowsUnit($unit), $label.' '.$unit);
                $this->card($field)->set('data.unit', $unit)->call('save')->assertHasErrors(['data.unit']);
            }
        }
        $width = $this->field('c_fold_gap', 'Ширина складки');
        $this->assertTrue($width->allowsUnit('px') && $width->allowsUnit('cm'));
        $width->update(['unit' => 'cm']);
        $this->assertFalse($width->refresh()->allowsUnit('px'));
    }

    #[Test]
    public function two_open_cards_never_undo_each_other(): void
    {
        $limit = $this->field('c_child_limit', 'Максимальна вага дитини, кг');
        [, $configuration] = $this->mapped($limit, 'limit');
        $row = md5($configuration->id.'|'.$limit->fieldBindings()->sole()->id.'|limit');
        [$one, $other, $third] = [$this->card($limit), $this->card($limit), $this->card($limit)];

        $one->fillForm(['is_safety' => true, 'other_measures' => ['крісло'], 'bindings.product.is_filterable' => true, 'visibility.b2b' => true])
            ->set("data.channels.{$row}", 'g')->call('save')->assertHasNoErrors();
        $other->fillForm(['label' => 'Максимальна вага малюка, кг', 'bindings.product.is_sortable' => true])->call('save')->assertHasNoErrors();

        $limit->refresh();
        $this->assertSame(['Максимальна вага малюка, кг', true, ['крісло']], [$limit->localizedLabel(), $limit->is_safety, $limit->other_measures]);
        $this->assertSame('g', FieldMapping::query()->sole()->external_unit);
        $binding = $limit->fieldBindings()->sole();
        $this->assertTrue($binding->is_filterable && $binding->is_sortable && $binding->visibility_settings['b2b']);

        // Both have changed the same value: nothing is lost in silence, and the second «save» is a decision.
        $third->set("data.channels.{$row}", 'lb')->call('save')->assertHasErrors(["data.channels.{$row}"])->assertSee('Зараз збережено: г.');
        $this->assertSame('g', FieldMapping::query()->sole()->external_unit);
        $third->call('save')->assertHasNoErrors();
        $this->assertSame('lb', FieldMapping::query()->sole()->external_unit);
        $this->assertSame('Максимальна вага малюка, кг', $limit->refresh()->localizedLabel());
    }

    #[Test]
    public function an_attribute_with_a_unit_gets_no_number_without_one(): void
    {
        $height = $this->field('c_folded', 'Висота у складеному вигляді');
        [, $configuration] = $this->mapped($height, 'height_mm');
        $this->assertSame([['from' => null, 'to' => 'mm']], array_column($this->sent($configuration), 'unit_conversion'));

        $this->card($height)->assertSee('число не передаватиметься')->fillForm(['unit' => 'cm'])->call('save')->assertHasNoErrors();
        $this->assertSame([['from' => 'cm', 'to' => 'mm']], array_column($this->sent($configuration), 'unit_conversion'));

        // Nothing chosen means the unit the attribute states, never the one of the catalogue.
        $row = md5($configuration->id.'|'.$height->fieldBindings()->sole()->id.'|height_mm');
        $this->card($height)->set("data.channels.{$row}", null)->assertSee('Автоматично: мм')->call('save')->assertHasNoErrors();
        $this->assertSame([['from' => 'cm', 'to' => 'mm']], array_column($this->sent($configuration), 'unit_conversion'));
        $this->card($height)->set("data.channels.{$row}", 'cm')->call('save')->assertHasNoErrors();
        $this->assertSame([], array_column($this->sent($configuration), 'unit_conversion'));

        // A count needs no unit.
        $wheels = $this->field('c_wheels', 'Кількість коліс');
        [, $counted] = $this->mapped($wheels, 'wheels_pcs');
        $this->assertSame([], array_column($this->sent($counted), 'unit_conversion'));
    }

    #[Test]
    public function the_shipping_weight_never_gets_a_unit_in_a_mapping(): void
    {
        $weight = $this->field('c_weight', 'Вага, кг');
        [$account, $configuration] = $this->mapped($weight, 'weight');
        $binding = $weight->fieldBindings()->sole();

        app(FieldMappingMutationService::class)->setExternalUnit($account, $configuration->id, $binding->id, 'weight', 'g');
        $this->assertNull(FieldMapping::query()->sole()->external_unit);
        $this->card($weight)->assertSee('задає сам магазин');
        Livewire::test(ManageSyncFieldMappings::class, ['account' => $account->id, 'configuration' => $configuration->id])
            ->mountAction('changeMapping', ['fieldBindingId' => $binding->id, 'externalFieldKey' => 'weight', 'adobeProductAttributeSetId' => null])
            ->setActionData(['external_field_key' => 'weight'])->assertFormFieldHidden('external_unit');
    }

    #[Test]
    public function choosing_the_same_attribute_again_keeps_its_unit(): void
    {
        $height = $this->field('c_height', 'Висота, см');
        [$account, $configuration] = $this->mapped($height, 'height');
        $binding = $height->fieldBindings()->sole();
        $page = Livewire::test(ManageSyncFieldMappings::class, ['account' => $account->id, 'configuration' => $configuration->id])
            ->mountAction('changeMapping', ['fieldBindingId' => $binding->id, 'externalFieldKey' => 'height', 'adobeProductAttributeSetId' => null])
            ->setActionData(['external_field_key' => 'height']);
        // Somebody chooses the unit in the card while the dialog is open.
        app(FieldMappingMutationService::class)->setExternalUnit($account, $configuration->id, $binding->id, 'height', 'mm');
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('mm', FieldMapping::query()->sole()->external_unit);

        $page->mountAction('changeMapping', ['fieldBindingId' => $binding->id, 'externalFieldKey' => 'height', 'adobeProductAttributeSetId' => null])
            ->setActionData(['external_field_key' => 'height'])->assertSchemaStateSet(['external_unit' => 'mm'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('mm', FieldMapping::query()->sole()->external_unit);
    }

    /** @param array<string, string> $labels attribute => its name in the structure read again */
    private function relabel(ConnectorAccount $account, array $labels, int $later = 1): void
    {
        $snapshot = $this->publishAuthoritativeSnapshot($account, array_keys($labels), now()->addSeconds($later));
        foreach ($labels as $key => $label) {
            ConnectorSchemaSnapshotField::withoutWorkspaceScope()->where('snapshot_id', $snapshot->id)->where('external_field_key', $key)->update(['external_label' => $label]);
        }
        app(ConnectorSchemaFieldClassificationProjector::class)->project($account, ConnectorSchemaSource::query()->findOrFail($snapshot->connector_schema_source_id), $snapshot);
    }

    private function card(FieldDefinition $field): Testable
    {
        return Livewire::test(FieldMeasurePanel::class, ['fieldId' => $field->id, 'queue' => [$field->id]]);
    }

    /** @return list<array<string, mixed>> */
    private function sent(SyncConfiguration $configuration): array
    {
        return app(SyncPreviewConfigurationSnapshotBuilder::class)->build($configuration->refresh(), SyncSemanticOperation::Export)['field_mappings'];
    }

    /**
     * @param  list<string>  $more
     * @return array{ConnectorAccount, SyncConfiguration}
     */
    private function mapped(FieldDefinition $field, string $attribute, array $more = []): array
    {
        $account = $this->createConnectorAccount();
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id, 'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products, 'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled, 'configuration_revision' => 'first',
        ]);
        $this->publishAuthoritativeSnapshot($account, [$attribute, ...$more]);
        app(FieldMappingMutationService::class)->confirm($account, $configuration->id, $field->fieldBindings()->sole()->id, $attribute);

        return [$account, $configuration];
    }

    /** @param list<string> $permissions */
    private function user(array $permissions): User
    {
        $user = User::factory()->create(['role' => UserRole::Manager, 'is_active' => true]);
        $this->assignRoleToMembership($this->makeWorkspaceMembership($this->workspace, $user), $this->createRoleWithPermissions($this->workspace->id, 'Role '.$user->id, $permissions));

        return $user;
    }

    private function field(string $code, string $label, ?string $unit = null): FieldDefinition
    {
        return app(FieldDefinitionMutationService::class)->create($this->manager, $this->workspace, new CreateFieldData(
            scope: AttributeScope::WorkspaceCustom, code: $code, localizedLabels: ['uk' => $label], dataType: AttributeDataType::Decimal,
            assignmentLevel: FieldAssignmentLevel::Product, fieldGroup: 'characteristics', productTypeId: null,
            confirmDistinctField: true, unit: $unit,
        ));
    }
}
