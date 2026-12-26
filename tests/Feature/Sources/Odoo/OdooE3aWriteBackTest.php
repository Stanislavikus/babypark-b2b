<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\ProductLifecycleStatus;
use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceRecordState;
use App\Enums\SourceWriteOperationStatus;
use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Models\Brand;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\SourceWriteOperation;
use App\Models\User;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Services\Sources\Odoo\Write\OdooNameAutoReturn;
use App\Services\Sources\Odoo\Write\OdooNameWriteBackService;
use App\Services\Sources\Odoo\Write\OdooWriteBackEchoSuppressor;
use App\Services\Sources\Records\SourceRecordInput;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonInterface;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\FieldDefinitionSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE3aWriteBackTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->bindFakeOdooTransport();
    }

    #[Test]
    public function dry_run_makes_no_http_and_no_journal_rows(): void
    {
        ['product' => $product, 'user' => $user, 'workspace' => $workspace] = $this->writeReadyFixture();

        app(OdooNameWriteBackService::class)->push($user, $workspace, $product, dryRun: true);

        $this->assertSame([], $this->odooTransport->recorded);
        $this->assertSame(0, SourceWriteOperation::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function disabled_write_makes_no_http(): void
    {
        ['product' => $product, 'user' => $user, 'workspace' => $workspace, 'source' => $source] = $this->writeReadyFixture();
        $settings = is_array($source->settings) ? $source->settings : [];
        $settings['write_enabled'] = false;
        $source->settings = $settings;
        $source->save();

        app(OdooNameWriteBackService::class)->push($user, $workspace, $product);

        $this->assertSame([], $this->odooTransport->recorded);
    }

    #[Test]
    public function outside_write_scope_makes_no_http(): void
    {
        ['product' => $product, 'user' => $user, 'workspace' => $workspace, 'source' => $source] = $this->writeReadyFixture();
        $settings = is_array($source->settings) ? $source->settings : [];
        $settings['write_scope'] = ['odoo_ids' => [999]];
        $source->settings = $settings;
        $source->save();

        app(OdooNameWriteBackService::class)->push($user, $workspace, $product);

        $this->assertSame([], $this->odooTransport->recorded);
    }

    #[Test]
    public function approved_names_of_new_products_go_back_once_and_only_when_switched_on(): void
    {
        ['product' => $product, 'user' => $user, 'workspace' => $workspace, 'source' => $source] = $this->writeReadyFixture();
        // Not in the list of the write scope, like every product created after the pilot.
        $source->update(['settings' => [...$source->settings, 'write_scope' => ['odoo_ids' => [999]]]]);
        $record = SourceRecord::withoutWorkspaceScope()->where('product_id', $product->id)->firstOrFail();
        $record->update([
            'intake_state' => SourceRecordIntakeState::Queued,
            'source_state' => SourceRecordState::Active,
            'source_snapshot' => ['name' => 'Стара назва Odoo', 'prep_state' => 'prep', 'origin_supplier_name' => 'Назва постачальника', 'create_date' => now('UTC')->addMinute()->format('Y-m-d H:i:s')],
            'first_seen_at' => now()->addMinute(),
        ]);
        $names = app(OdooNameAutoReturn::class);
        $approve = fn (LocalizedValueOrigin $origin) => ProductLocalizedValueProvenance::withoutGlobalScopes()->updateOrCreate(
            ['workspace_id' => $product->workspace_id, 'product_id' => $product->id, 'field' => LocalizedProductField::Name, 'locale' => 'uk'],
            ['origin' => $origin],
        );

        $approve(LocalizedValueOrigin::Manual);
        $this->assertSame(0, $names->run($source));

        $names->setEnabled($user, $source, true);
        $source->refresh();
        $approve(LocalizedValueOrigin::Import);
        $this->assertSame(0, $names->run($source));

        $approve(LocalizedValueOrigin::Manual);
        $this->assertSame('outside_write_scope', app(OdooNameWriteBackService::class)->push($user, $workspace, $product)->skipReason, 'The switch does not widen the button.');

        $this->odooTransport->pushJson(200, ['result' => ['status' => 'proposed']]);
        $this->assertSame(1, $names->run($source));
        $this->assertStringContainsString('Нова назва SaaS', $this->odooTransport->allRequestBodies()[0]);

        // Odoo answered: the next read does not ask again.
        $this->assertSame(0, $names->run($source));
        $this->assertCount(1, $this->odooTransport->recorded);
    }

    #[Test]
    public function only_cards_created_since_the_switch_was_turned_on_go_back(): void
    {
        ['product' => $product, 'user' => $user, 'source' => $source] = $this->writeReadyFixture();
        $this->approvedNewProduct($product, 'uk');
        $record = SourceRecord::withoutWorkspaceScope()->where('product_id', $product->id)->firstOrFail();
        $names = app(OdooNameAutoReturn::class);
        $this->travelTo(now()->startOfSecond());
        $names->setEnabled($user, $source, true);
        $since = $source->refresh()->settings['return_names_since'];
        $seen = function (?CarbonInterface $created, CarbonInterface $first) use ($record, $names, $source): int {
            $record->update([
                'source_snapshot' => [...$record->source_snapshot, 'create_date' => $created?->copy()->utc()->format('Y-m-d H:i:s')],
                'first_seen_at' => $first,
            ]);

            return $names->run($source);
        };

        $this->assertSame(0, $seen(now()->subDay(), now()->subHour()), 'It already stood in the queue.');
        $this->assertSame(0, $seen(now()->subSecond(), now()->addMinute()), 'An old card read for the first time only now.');
        $this->assertSame(0, $seen(null, now()->addMinute()), 'Nobody knows when it was created.');
        $this->assertSame([], $this->odooTransport->recorded);

        // Saving the page again does not move the start, switching off and on does.
        $this->travel(10)->minutes();
        $names->setEnabled($user, $source, true);
        $this->assertSame($since, $source->refresh()->settings['return_names_since']);
        $names->setEnabled($user, $source, false);
        $this->assertArrayNotHasKey('return_names_since', $source->refresh()->settings);
        $names->setEnabled($user, $source, true);
        $source->refresh();
        $this->assertSame(0, $seen(now()->subMinutes(5), now()->subMinutes(5)), 'It came while the return was off.');
        $this->assertSame([], $this->odooTransport->recorded);

        $this->odooTransport->pushJson(200, ['result' => ['status' => 'proposed']]);
        $this->assertSame(1, $seen(now(), now()));
    }

    #[Test]
    public function a_trial_sends_only_the_named_cards_once_and_leaves_the_return_off(): void
    {
        ['product' => $product, 'source' => $source] = $this->writeReadyFixture();
        $this->approvedNewProduct($product, 'uk');
        $names = app(OdooNameAutoReturn::class);

        foreach ([[], ['--id' => ['']], ['--id' => ['42', 'x']]] as $broken) {
            $this->artisan('sources:odoo-try-name-return', ['source' => $source->id, ...$broken])->assertFailed();
        }
        $this->artisan('sources:odoo-try-name-return', ['source' => $source->id, '--id' => ['998']])->expectsOutput('Names sent: 0')->assertSuccessful();
        $this->assertSame([], $this->odooTransport->recorded);

        // Odoo refuses: the return is off all the same.
        $this->odooTransport->pushJson(403, ['error' => 'x']);
        $this->artisan('sources:odoo-try-name-return', ['source' => $source->id, '--id' => ['42']])->assertSuccessful();
        $this->assertNotSame([], $this->odooTransport->recorded);
        $sent = count($this->odooTransport->recorded);
        $this->assertArrayNotHasKey('return_names_since', $source->refresh()->settings);
        $this->assertSame(0, $names->run($source));
        $this->assertCount($sent, $this->odooTransport->recorded);

        $source->update(['settings' => [...$source->settings, 'return_names_since' => now()->toIso8601String()]]);
        $this->artisan('sources:odoo-try-name-return', ['source' => $source->id, '--id' => ['42']])->assertFailed();
    }

    #[Test]
    public function a_shop_with_another_main_language_sends_only_the_name_in_the_language_of_odoo(): void
    {
        ['product' => $product, 'user' => $user, 'workspace' => $workspace, 'source' => $source] = $this->writeReadyFixture();
        $workspace->update(['content_primary_locale' => 'de', 'content_locales' => ['de', 'uk']]);
        $texts = app(ProductLocalizedValueWriter::class);
        $texts->set($product, LocalizedProductField::Name, 'de', 'Kinderwagen Rot', LocalizedValueOrigin::Manual);
        $texts->clear($product->refresh(), LocalizedProductField::Name, 'uk');
        $this->assertSame('Kinderwagen Rot', $product->refresh()->name);
        $this->approvedNewProduct($product, 'uk');
        $names = app(OdooNameAutoReturn::class);

        $this->assertSame(0, $names->trial($source, [42]));
        $this->assertSame('empty_name', app(OdooNameWriteBackService::class)->push($user, $workspace->refresh(), $product)->skipReason);
        $this->assertSame([], $this->odooTransport->recorded);

        $texts->set($product, LocalizedProductField::Name, 'uk', 'Коляска червона', LocalizedValueOrigin::Manual);
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'proposed']]);
        $this->assertSame(1, $names->trial($source, [42]));
        $body = json_encode(json_decode($this->odooTransport->allRequestBodies()[0], true), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Коляска червона', $body);
        $this->assertStringNotContainsString('Kinderwagen', $body);
    }

    #[Test]
    public function an_accepted_name_the_data_speaks_against_waits_for_a_person(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        ['product' => $product, 'user' => $user, 'workspace' => $workspace, 'source' => $source] = $this->writeReadyFixture();
        // A tool shop that does not rely on its colour field, so the difference does not stop the filling itself.
        Brand::query()->create(['workspace_id' => $workspace->id, 'name' => 'Bosch', 'is_active' => true]);
        $versions = ProcessVersions::of(NameSettings::class);
        $versions->activate($user, $workspace, $versions->saveDraft($user, $workspace, [
            'types' => [[
                ...NameSettings::newWord('дриль'), 'id' => 'drill',
                'words' => ['uk' => 'дриль', 'ru' => 'дрель', 'en' => 'drill', 'de' => 'Bohrmaschine'],
            ]],
            'trust_color_field' => false,
        ])->id);
        $names = app(OdooNameAutoReturn::class);
        $names->setEnabled($user, $source, true);
        $source->refresh();

        $this->approvedNewProduct($product, 'uk');
        $record = SourceRecord::withoutWorkspaceScope()->where('product_id', $product->id)->firstOrFail();
        $record->update([
            'source_snapshot' => [...$record->source_snapshot, 'origin_supplier_name' => 'Дриль модель GSB-13 RED, т.м. Bosch', 'create_date' => now('UTC')->addMinute()->format('Y-m-d H:i:s')],
            'first_seen_at' => now()->addMinute(),
        ]);
        ProductLocalizedValueProvenance::withoutGlobalScopes()->where('product_id', $product->id)->update(['origin' => LocalizedValueOrigin::Import]);
        $product->update(['data_source_id' => $source->id, 'lifecycle_status' => ProductLifecycleStatus::Draft]);
        $variant = ProductVariant::query()->create(['workspace_id' => $workspace->id, 'product_id' => $product->id, 'sku' => 'GSB-13-V']);
        $color = VariantFieldValue::query()->create([
            'workspace_id' => $workspace->id, 'variant_id' => $variant->id, 'value_text' => 'blue',
            'field_binding_id' => FieldBinding::query()->whereHas('fieldDefinition', static fn ($query) => $query->where('code', 'color'))->sole()->id,
        ]);

        $preparation = app(ProductPreparationService::class);
        $plans = $preparation->plan($workspace, [$product->id], NameSettings::normalize($versions->settings($workspace)));
        $this->assertSame([$product->id], $preparation->apply($workspace, $plans, $user));
        $name = $product->refresh()->name_translations['uk'];
        $this->assertStringContainsString('GSB-13', $name);
        $this->assertSame(LocalizedValueOrigin::AiAccepted, ProductLocalizedValueProvenance::withoutGlobalScopes()->where('product_id', $product->id)->where('locale', 'uk')->sole()->origin);

        // The supplier says red, the card says blue.
        $this->assertSame(0, $names->run($source));
        $this->assertSame([$product->id => $name], $names->waiting($source));
        Livewire::actingAs($user)->test(ManageOdooDataSource::class)->assertSee(__('odoo.health.banners.waiting_names', ['count' => 1]))->assertSee($name);

        // The supplier has renamed the product since the name was accepted.
        $color->update(['value_text' => 'red']);
        $this->assertSame([], $names->waiting($source));
        $record->update(['source_snapshot' => [...$record->source_snapshot, 'origin_supplier_name' => 'Дриль модель GSB-14 RED, т.м. Bosch']]);
        $this->assertSame(0, $names->run($source));
        $this->assertSame([$product->id => $name], $names->waiting($source));
        $this->assertSame(0, $this->withSwitchOff($user, $source, fn (): int => $names->trial($source, [42])), 'A trial obeys the same rule.');
        $this->assertSame([], $this->odooTransport->recorded);

        // A person has settled it.
        app(ProductLocalizedValueWriter::class)->set($product, LocalizedProductField::Name, 'uk', 'Дриль Bosch GSB-14', LocalizedValueOrigin::Manual);
        $record->update(['source_snapshot' => [...$record->source_snapshot, 'create_date' => now('UTC')->addHour()->format('Y-m-d H:i:s')], 'first_seen_at' => now()->addHour()]);
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'proposed']]);
        $this->assertSame(1, $names->run($source));
        $this->assertSame([], $names->waiting($source));
    }

    private function withSwitchOff(User $user, DataSource $source, callable $call): int
    {
        $names = app(OdooNameAutoReturn::class);
        $names->setEnabled($user, $source, false);
        $source->refresh();
        $result = $call();
        $names->setEnabled($user, $source, true);
        $source->refresh();

        return $result;
    }

    private function approvedNewProduct(Product $product, string $locale): void
    {
        SourceRecord::withoutWorkspaceScope()->where('product_id', $product->id)->firstOrFail()->update([
            'intake_state' => SourceRecordIntakeState::Queued,
            'source_state' => SourceRecordState::Active,
            'source_snapshot' => ['name' => 'Стара назва Odoo', 'prep_state' => 'prep', 'origin_supplier_name' => 'Назва постачальника'],
        ]);
        ProductLocalizedValueProvenance::withoutGlobalScopes()->updateOrCreate(
            ['workspace_id' => $product->workspace_id, 'product_id' => $product->id, 'field' => LocalizedProductField::Name, 'locale' => $locale],
            ['origin' => LocalizedValueOrigin::Manual],
        );
    }

    #[Test]
    public function pending_journal_row_exists_before_http(): void
    {
        ['product' => $product, 'user' => $user, 'workspace' => $workspace] = $this->writeReadyFixture();

        $this->odooTransport->pushJson(200, ['result' => ['status' => 'applied']]);
        $this->odooTransport->pushJson(200, [
            'result' => [[
                'id' => 42,
                'name' => 'Нова назва SaaS',
                'default_code' => false,
                'barcode' => false,
                'active' => true,
                'write_date' => '2026-12-21 10:00:00',
                'create_date' => '2026-12-21 09:00:00',
                'categ_id' => [1, 'Cat'],
                'weight' => 0,
                'volume' => 0,
                'uom_id' => [1, 'Unit'],
                'type' => 'consu',
                'list_price' => 0,
                'product_variant_count' => 1,
            ]],
        ]);

        app(OdooNameWriteBackService::class)->push($user, $workspace, $product);

        $row = SourceWriteOperation::withoutWorkspaceScope()->first();
        $this->assertNotNull($row);
        $this->assertNotSame(SourceWriteOperationStatus::Pending, $row->status);
        $this->assertNotNull($row->requested_at);
    }

    #[Test]
    public function replacing_reader_key_does_not_erase_writer_key(): void
    {
        $fixture = $this->writeReadyFixture();
        $reader = $this->connectorAccountFor($fixture['source']);
        $writerId = $fixture['source']->settings['write_connector_account_id'] ?? null;
        $this->assertNotNull($writerId);

        $reader->credentials = ['api_key' => 'new-reader-key-only'];
        $reader->save();

        $writer = ConnectorAccount::withoutWorkspaceScope()->find($writerId);
        $this->assertSame('writer-fixture-key', $writer?->credentials['api_key'] ?? null);
    }

    #[Test]
    public function echo_suppressor_skips_change_marker_for_own_name_write(): void
    {
        $fixture = $this->writeReadyFixture();
        $record = SourceRecord::withoutWorkspaceScope()
            ->where('product_id', $fixture['product']->id)
            ->firstOrFail();

        SourceWriteOperation::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $fixture['product']->id,
            'external_id' => $record->external_id,
            'operation' => 'set_name',
            'request_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'x'),
            'intended_value' => 'Нова назва',
            'status' => SourceWriteOperationStatus::Applied,
            'attempts' => 1,
            'requested_at' => now(),
            'completed_at' => now(),
        ]);

        $snapshot = is_array($record->source_snapshot) ? $record->source_snapshot : [];
        $significant = $snapshot;
        $significant['name'] = 'Нова назва';

        $incoming = SourceRecordInput::make(
            externalModel: $record->external_model,
            externalId: $record->external_id,
            externalUid: null,
            parentExternalId: null,
            sku: $record->sku,
            barcode: $record->barcode,
            active: true,
            updatedAt: now(),
            significantFields: $significant,
            snapshot: $significant,
        );

        $prepared = app(OdooWriteBackEchoSuppressor::class)->apply($record, $incoming);
        $this->assertTrue($prepared->suppressChangeOutcome);
    }

    #[Test]
    public function echo_suppressor_fails_when_second_field_changes(): void
    {
        $fixture = $this->writeReadyFixture();
        $record = SourceRecord::withoutWorkspaceScope()
            ->where('product_id', $fixture['product']->id)
            ->firstOrFail();

        SourceWriteOperation::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $fixture['product']->id,
            'external_id' => $record->external_id,
            'operation' => 'set_name',
            'request_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'x'),
            'intended_value' => 'Нова назва',
            'status' => SourceWriteOperationStatus::Applied,
            'attempts' => 1,
            'requested_at' => now(),
            'completed_at' => now(),
        ]);

        $snapshot = is_array($record->source_snapshot) ? $record->source_snapshot : [];
        $significant = $snapshot;
        $significant['name'] = 'Нова назва';
        $significant['weight'] = 99;

        $incoming = SourceRecordInput::make(
            externalModel: $record->external_model,
            externalId: $record->external_id,
            externalUid: null,
            parentExternalId: null,
            sku: $record->sku,
            barcode: $record->barcode,
            active: true,
            updatedAt: now(),
            significantFields: $significant,
            snapshot: $significant,
        );

        $prepared = app(OdooWriteBackEchoSuppressor::class)->apply($record, $incoming);
        $this->assertFalse($prepared->suppressChangeOutcome);
    }

    /**
     * @return array{source: DataSource, product: Product, user: User, workspace: Workspace}
     */
    private function writeReadyFixture(): array
    {
        $workspace = $this->defaultWorkspace();
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo writer',
            [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS],
        );
        $this->assignRoleToMembership($membership, $role);
        $user = $membership->user;

        $bootstrapSource = $this->odooSource();
        $definitionId = $this->connectorAccountFor($bootstrapSource)->connector_definition_id;
        $bootstrapSource->delete();

        $reader = ConnectorAccount::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_definition_id' => $definitionId,
            'name' => 'reader',
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'credentials' => ['api_key' => 'reader-key'],
            'settings' => [],
        ]);

        $source = $this->odooSource([
            'connector_account_id' => (string) $reader->id,
            'reading_verified' => true,
            'writing_verified' => true,
            'write_enabled' => true,
            'write_scope' => ['odoo_ids' => [42]],
        ]);

        $writer = ConnectorAccount::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_definition_id' => $reader->connector_definition_id,
            'name' => 'writer',
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'credentials' => ['api_key' => 'writer-fixture-key'],
            'settings' => ['role' => 'writer'],
        ]);

        $settings = is_array($source->settings) ? $source->settings : [];
        $settings['write_connector_account_id'] = (string) $writer->id;
        $source->settings = $settings;
        $source->save();

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'sku' => 'E3A-'.uniqid(),
            'name' => 'Нова назва SaaS',
            'is_active' => true,
        ]);

        SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_model' => 'product.template',
            'external_id' => '42',
            'product_id' => $product->id,
            'source_snapshot' => ['name' => 'Стара назва Odoo', 'prep_state' => 'prep'],
            'source_hash' => hash('sha256', 'baseline'),
        ]);

        return [
            'source' => $source->fresh(),
            'product' => $product,
            'user' => $user,
            'workspace' => $workspace,
        ];
    }
}
