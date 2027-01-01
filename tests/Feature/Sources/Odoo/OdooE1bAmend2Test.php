<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\ProductLifecycleStatus;
use App\Enums\SourceRecordIntakeState;
use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Filament\Pages\Sources\OdooNewProductsQueue;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeAlreadyProcessedException;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use App\Services\Sources\Odoo\OdooConnectionSetupService;
use App\Services\Sources\Odoo\OdooIntakeQueueQuery;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooSourceHealth;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Connectors\Transport\ConnectorDestinationKind;
use App\Support\Connectors\Transport\ConnectorDestinationResolver;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\ValidatedConnectorDestination;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\UriInterface;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1bAmend2Test extends TestCase
{
    use CreatesConnectorAccountFixtures;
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
        $this->bindSsrfResolverStub();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function bindSsrfResolverStub(): void
    {
        $this->app->instance(ConnectorDestinationResolver::class, new class implements ConnectorDestinationResolver
        {
            public function resolveAndValidate(UriInterface $uri, ConnectorTransportDeadline $deadline): ValidatedConnectorDestination
            {
                return new ValidatedConnectorDestination(
                    ConnectorDestinationKind::DnsHostname,
                    'https',
                    (string) $uri->getHost(),
                    443,
                    null,
                );
            }
        });
    }

    private function manager(Workspace $workspace): User
    {
        $user = User::factory()->create();
        $this->grantExactWorkspacePermissions($workspace, $user, [
            WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        return $user;
    }

    /**
     * @param  list<array{external_id: string, sku: ?string, attributes?: list<array{0: string, 1: string}>}>  $variants
     */
    private function seedVariantFamily(
        DataSource $source,
        string $templateExternalId,
        string $templateName,
        array $variants,
    ): SourceRecord {
        $upserter = app(SourceRecordUpserter::class);
        $count = count($variants);

        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: $templateExternalId,
            externalUid: null,
            parentExternalId: null,
            sku: null,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => $templateName, 'variant_count' => $count],
            snapshot: [
                'name' => $templateName,
                'variant_count' => $count,
                'create_date' => '2026-12-01 09:00:00',
                'active' => true,
            ],
        ));

        foreach ($variants as $variant) {
            $attributes = $variant['attributes'] ?? [['Розмір', 'M']];
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_VARIANT,
                externalId: $variant['external_id'],
                externalUid: null,
                parentExternalId: $templateExternalId,
                sku: $variant['sku'],
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'Variant '.$variant['external_id']],
                snapshot: [
                    'name' => 'Variant '.$variant['external_id'],
                    'variant_attributes' => $attributes,
                    'create_date' => '2026-12-01 09:00:00',
                    'active' => true,
                ],
            ));
        }

        return SourceRecord::withoutWorkspaceScope()
            ->where('external_id', $templateExternalId)
            ->firstOrFail();
    }

    #[Test]
    public function create_card_for_three_variant_family_links_rows_without_product_id_on_variants(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $template = $this->seedVariantFamily($source, 'fam-3', 'Family three', [
            ['external_id' => 'v-31', 'sku' => 'SKU-31', 'attributes' => [['Колір', 'Червоний']]],
            ['external_id' => 'v-32', 'sku' => 'SKU-32', 'attributes' => [['Колір', 'Синій']]],
            ['external_id' => 'v-33', 'sku' => 'SKU-33', 'attributes' => [['Колір', 'Зелений']]],
        ]);

        $service = app(OdooIntakeQueueService::class);
        $product = $service->createCard($manager, $workspace, $source, $template, ['name' => 'Family three card']);

        $this->assertCount(3, $product->variants);
        $this->assertEqualsCanonicalizing(
            ['SKU-31', 'SKU-32', 'SKU-33'],
            $product->variants->pluck('sku')->all(),
        );

        $templateFresh = $template->fresh();
        $this->assertNotNull($templateFresh->product_id);
        $this->assertNull($templateFresh->product_variant_id);

        foreach (['v-31', 'v-32', 'v-33'] as $externalId) {
            $row = SourceRecord::withoutWorkspaceScope()->where('external_id', $externalId)->firstOrFail();
            $this->assertNull($row->product_id);
            $this->assertNotNull($row->product_variant_id);
            $this->assertNull($row->conflict_code);
        }

        app(SourceRecordConflictDetector::class)->reapplyForDataSource((string) $workspace->id, (string) $source->id);

        $this->assertSame(
            0,
            SourceRecord::withoutWorkspaceScope()
                ->where('data_source_id', $source->id)
                ->whereNotNull('conflict_code')
                ->count(),
        );

        $this->expectException(OdooIntakeAlreadyProcessedException::class);
        $service->createCard($manager, $workspace, $source, $template->fresh(), ['name' => 'Again']);
    }

    #[Test]
    public function bulk_create_three_variant_family_via_livewire(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $template = $this->seedVariantFamily($source, 'fam-bulk', 'Bulk family', [
            ['external_id' => 'vb-1', 'sku' => 'BULK-V1'],
            ['external_id' => 'vb-2', 'sku' => 'BULK-V2'],
            ['external_id' => 'vb-3', 'sku' => 'BULK-V3'],
        ]);

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->callTableBulkAction('bulk_create', [$template])
            ->assertHasNoErrors()
            ->assertNotified(
                Notification::make()
                    ->success()
                    ->title(__('odoo.queue.notifications.bulk_result', [
                        'created' => 1,
                        'skipped' => 0,
                        'failed' => 0,
                    ])),
            );

        $this->assertNotNull($template->fresh()->product_id);
        $this->assertSame(
            3,
            SourceRecord::withoutWorkspaceScope()
                ->where('parent_external_id', 'fam-bulk')
                ->whereNotNull('product_variant_id')
                ->whereNull('product_id')
                ->count(),
        );
    }

    #[Test]
    public function create_card_rejects_family_when_variant_missing_sku(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $template = $this->seedVariantFamily($source, 'fam-bad', 'Bad family', [
            ['external_id' => 'bad-1', 'sku' => 'GOOD-SKU'],
            ['external_id' => 'bad-2', 'sku' => null],
        ]);

        $productsBefore = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->count();

        try {
            app(OdooIntakeQueueService::class)->createCard(
                $manager,
                $workspace,
                $source,
                $template,
                ['name' => 'Should not exist'],
            );
            $this->fail('Expected validation exception.');
        } catch (OdooIntakeValidationException $exception) {
            $this->assertStringContainsString('bad-2', $exception->getMessage());
        }

        $this->assertSame($productsBefore, Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->count());
        $this->assertNull($template->fresh()->product_id);
    }

    #[Test]
    public function remote_sku_tab_shows_linked_variant_and_platform_sku_from_variant(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Linked',
            'sku' => 'PARENT-SKU',
            'is_active' => true,
            'lifecycle_status' => ProductLifecycleStatus::Draft,
            'data_source_id' => $source->id,
        ]);

        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'product_id' => $product->id,
            'sku' => 'PLATFORM-V-SKU',
            'is_active' => true,
        ]);

        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_VARIANT,
            externalId: 'chg-1',
            externalUid: null,
            parentExternalId: 'chg-t',
            sku: 'ODOO-V-SKU',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-10 10:00:00'),
            significantFields: ['name' => 'Changed variant'],
            snapshot: [
                'name' => 'Changed variant',
                'sku_remote_changed' => true,
                'create_date' => '2026-12-01 09:00:00',
            ],
        ));

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', 'chg-1')->firstOrFail();
        $record->product_variant_id = $variant->id;
        $record->save();

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->call('setTab', OdooIntakeQueueQuery::TAB_REMOTE_SKU_CHANGES)
            ->assertHasNoErrors()
            ->assertCanSeeTableRecords([$record])
            ->assertSee('PLATFORM-V-SKU')
            ->assertSee('ODOO-V-SKU');
    }

    #[Test]
    public function health_counters_ignore_variant_rows_in_family(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $this->seedVariantFamily($source, 'fam-health', 'Health family', [
            ['external_id' => 'h-1', 'sku' => 'H-1'],
            ['external_id' => 'h-2', 'sku' => 'H-2'],
        ]);

        SourceRecord::withoutWorkspaceScope()
            ->where('external_id', 'h-1')
            ->update(['conflict_code' => 'sku_duplicate']);

        $health = app(OdooSourceHealth::class);
        $this->assertSame(1, $health->queuedUnlinkedCount($source));

        SourceRecord::withoutWorkspaceScope()
            ->where('external_id', 'fam-health')
            ->update(['conflict_code' => 'sku_duplicate']);

        $this->assertSame(1, $health->openConflictCount($source));
    }

    #[Test]
    public function bulk_create_notifies_with_scalar_counts_only(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $upserter = app(SourceRecordUpserter::class);

        foreach (['bulk-a', 'bulk-b'] as $externalId) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_TEMPLATE,
                externalId: $externalId,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKU-'.$externalId,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => $externalId, 'variant_count' => 1],
                snapshot: ['name' => $externalId, 'variant_count' => 1, 'active' => true],
            ));
        }

        $records = SourceRecord::withoutWorkspaceScope()
            ->whereIn('external_id', ['bulk-a', 'bulk-b'])
            ->get();

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->callTableBulkAction('bulk_create', $records->all())
            ->assertHasNoErrors()
            ->assertNotified(
                Notification::make()
                    ->success()
                    ->title(__('odoo.queue.notifications.bulk_result', [
                        'created' => 2,
                        'skipped' => 0,
                        'failed' => 0,
                    ])),
            );

        $this->assertSame(2, Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('data_source_id', $source->id)->count());
    }

    #[Test]
    public function bulk_create_partial_success_warns_with_skip_count(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $upserter = app(SourceRecordUpserter::class);

        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: 'ok-row',
            externalUid: null,
            parentExternalId: null,
            sku: 'OK-ROW',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'OK', 'variant_count' => 1],
            snapshot: ['name' => 'OK', 'variant_count' => 1, 'active' => true],
        ));

        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: 'conflict-row',
            externalUid: null,
            parentExternalId: null,
            sku: 'CONFLICT',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Conflict', 'variant_count' => 1],
            snapshot: ['name' => 'Conflict', 'variant_count' => 1, 'active' => true],
        ));

        $ok = SourceRecord::withoutWorkspaceScope()->where('external_id', 'ok-row')->firstOrFail();
        $conflict = SourceRecord::withoutWorkspaceScope()->where('external_id', 'conflict-row')->firstOrFail();
        $conflict->conflict_code = 'sku_duplicate';
        $conflict->save();

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->callTableBulkAction('bulk_create', [$ok, $conflict])
            ->assertHasNoErrors()
            ->assertNotified(
                Notification::make()
                    ->warning()
                    ->title(__('odoo.queue.notifications.bulk_result', [
                        'created' => 1,
                        'skipped' => 1,
                        'failed' => 0,
                    ])),
            );

        $this->assertNotNull($ok->fresh()->product_id);
        $this->assertNull($conflict->fresh()->product_id);
    }

    #[Test]
    public function bulk_add_to_queue_notifies_on_baseline_tab(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);

        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: 'base-1',
            externalUid: null,
            parentExternalId: null,
            sku: 'BASE-1',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Baseline', 'variant_count' => 1],
            snapshot: ['name' => 'Baseline', 'variant_count' => 1, 'active' => true],
        ));

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', 'base-1')->firstOrFail();
        $record->intake_state = SourceRecordIntakeState::Baseline;
        $record->save();

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->call('setTab', OdooIntakeQueueQuery::TAB_BASELINE)
            ->callTableBulkAction('bulk_add_to_queue', [$record])
            ->assertHasNoErrors()
            ->assertNotified(
                Notification::make()
                    ->success()
                    ->title(__('odoo.queue.notifications.bulk_added_to_queue', ['count' => 1])),
            );

        $this->assertSame(SourceRecordIntakeState::Queued, $record->fresh()->intake_state);
    }

    #[Test]
    public function link_second_template_to_same_product_returns_already_linked_message(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $service = app(OdooIntakeQueueService::class);
        $upserter = app(SourceRecordUpserter::class);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Target product',
            'sku' => 'TARGET-1',
            'is_active' => true,
            'lifecycle_status' => ProductLifecycleStatus::Draft,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'product_id' => $product->id,
            'sku' => 'TARGET-V',
            'is_active' => true,
        ]);

        foreach (['link-a', 'link-b'] as $externalId) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_TEMPLATE,
                externalId: $externalId,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKU-'.$externalId,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => $externalId, 'variant_count' => 1],
                snapshot: ['name' => $externalId, 'variant_count' => 1, 'active' => true],
            ));
        }

        $first = SourceRecord::withoutWorkspaceScope()->where('external_id', 'link-a')->firstOrFail();
        $second = SourceRecord::withoutWorkspaceScope()->where('external_id', 'link-b')->firstOrFail();

        $service->linkToProduct($manager, $workspace, $source, $first, $product, null);

        try {
            $service->linkToProduct($manager, $workspace, $source, $second, $product, null);
            $this->fail('Expected already_linked validation.');
        } catch (OdooIntakeValidationException $exception) {
            $this->assertSame(__('odoo.intake.errors.already_linked'), $exception->getMessage());
        }

        $this->assertNull($second->fresh()->product_id);
    }

    #[Test]
    public function link_second_variant_row_to_same_platform_variant_returns_already_linked_message(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $service = app(OdooIntakeQueueService::class);
        $upserter = app(SourceRecordUpserter::class);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Variant host',
            'sku' => 'HOST',
            'is_active' => true,
            'lifecycle_status' => ProductLifecycleStatus::Draft,
        ]);

        $platformVariant = ProductVariant::withoutWorkspaceScope()->create([
            'product_id' => $product->id,
            'sku' => 'SHARED-V',
            'is_active' => true,
        ]);

        foreach (['var-a', 'var-b'] as $externalId) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_VARIANT,
                externalId: $externalId,
                externalUid: null,
                parentExternalId: 'tmpl-x',
                sku: 'SKU-'.$externalId,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => $externalId],
                snapshot: ['name' => $externalId, 'active' => true],
            ));
        }

        $first = SourceRecord::withoutWorkspaceScope()->where('external_id', 'var-a')->firstOrFail();
        $second = SourceRecord::withoutWorkspaceScope()->where('external_id', 'var-b')->firstOrFail();

        $service->linkToProduct($manager, $workspace, $source, $first, $product, $platformVariant);

        try {
            $service->linkToProduct($manager, $workspace, $source, $second, $product, $platformVariant);
            $this->fail('Expected already_linked validation.');
        } catch (OdooIntakeValidationException $exception) {
            $this->assertSame(__('odoo.intake.errors.already_linked'), $exception->getMessage());
        }

        $this->assertNull($second->fresh()->product_variant_id);
    }

    #[Test]
    public function verify_and_replace_rejects_foreign_data_source_for_workspace(): void
    {
        $source = $this->odooSource(['reading_verified' => true]);
        $workspace = $source->workspace;
        $foreign = Workspace::query()->create(['name' => 'Foreign ws', 'is_default' => false]);
        $foreignSource = $this->odooSource();
        DataSource::withoutWorkspaceScope()->whereKey($foreignSource->id)->update(['workspace_id' => $foreign->id]);

        $manager = $this->manager($workspace);
        $credentialsBefore = $this->connectorAccountFor($foreignSource)->credentials;

        try {
            app(OdooConnectionSetupService::class)->verifyAndReplaceApiKey(
                $manager,
                $workspace,
                $foreignSource->fresh(),
                $this->connectorAccountFor($foreignSource),
                'new-key',
            );
            $this->fail('Expected access denied for foreign data source.');
        } catch (OdooIntakeValidationException) {
            $this->assertSame($credentialsBefore, $this->connectorAccountFor($foreignSource->fresh())->credentials);
        }
    }

    #[Test]
    public function submit_replace_key_uses_workspace_locator_not_client_data_source_id(): void
    {
        $this->odooTransport->pushJson(200, ['result' => 1]);

        $source = $this->odooSource(['reading_verified' => true]);
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);

        Livewire::actingAs($manager)
            ->test(ManageOdooDataSource::class)
            ->set('replacementKey', 'locator-key')
            ->call('submitReplaceKey')
            ->assertHasNoErrors()
            ->assertNotified(
                Notification::make()
                    ->success()
                    ->title(__('odoo.connection.notifications.key_replaced')),
            );

        $this->assertSame('locator-key', $this->connectorAccountFor($source->fresh())->credentials['api_key'] ?? null);
    }
}
