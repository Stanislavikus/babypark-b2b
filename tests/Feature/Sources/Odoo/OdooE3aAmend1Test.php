<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceWriteOperationStatus;
use App\Filament\Resources\ProductResource\Support\OdooWriteBackBulkAction;
use App\Jobs\Sources\PushOdooStatusJob;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\SourceWriteOperation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Write\OdooMagentoCategoryLinesFormatter;
use App\Services\Sources\Odoo\Write\OdooNameWriteBackService;
use App\Services\Sources\Odoo\Write\OdooPushStatusScheduler;
use App\Services\Sources\Odoo\Write\OdooStatusWriteBackService;
use App\Services\Sources\Odoo\Write\OdooWriteBackSaasUrlResolver;
use App\Services\Sources\Odoo\Write\OdooWriteOperationRepository;
use App\Services\Sources\Odoo\Write\OdooWriteResponseNormalizer;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE3aAmend1Test extends TestCase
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
    public function state_version_allocations_are_monotonic_and_unique_enforced(): void
    {
        $fixture = $this->writeReadyFixture();
        $record = SourceRecord::withoutWorkspaceScope()->where('product_id', $fixture['product']->id)->firstOrFail();
        $repo = app(OdooWriteOperationRepository::class);

        $first = $repo->createPendingStatusWithNextStateVersion($record, [
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $fixture['product']->id,
            'external_id' => $record->external_id,
            'payload_hash' => hash('sha256', 'a'),
        ], (string) Str::uuid());

        $second = $repo->createPendingStatusWithNextStateVersion($record, [
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $fixture['product']->id,
            'external_id' => $record->external_id,
            'payload_hash' => hash('sha256', 'b'),
        ], (string) Str::uuid());

        $this->assertSame(1, (int) $first->state_version);
        $this->assertSame(2, (int) $second->state_version);

        $this->expectException(UniqueConstraintViolationException::class);
        SourceWriteOperation::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $fixture['product']->id,
            'external_id' => $record->external_id,
            'operation' => 'set_status',
            'request_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'c'),
            'state_version' => 1,
            'status' => SourceWriteOperationStatus::Pending,
            'attempts' => 0,
            'requested_at' => now(),
        ]);
    }

    #[Test]
    public function auth_failure_disables_write_without_retrying(): void
    {
        $fixture = $this->writeReadyFixture();
        $this->odooTransport->pushJson(401, []);

        app(OdooNameWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);

        $source = DataSource::withoutWorkspaceScope()->find($fixture['source']->id);
        $source->refresh();
        $this->assertFalse((bool) ($source->settings['write_enabled'] ?? true));

        $operation = SourceWriteOperation::withoutWorkspaceScope()->latest()->first();
        $this->assertSame(1, (int) $operation->attempts);
        $this->assertSame('auth', $operation->reason);
        $this->assertCount(1, $this->odooTransport->recorded);
    }

    #[Test]
    public function forbidden_disables_write_without_retries(): void
    {
        $fixture = $this->writeReadyFixture();
        $this->odooTransport->pushJson(403, []);

        app(OdooNameWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);

        $source = DataSource::withoutWorkspaceScope()->find($fixture['source']->id);
        $this->assertFalse((bool) ($source->settings['write_enabled'] ?? true));
        $this->assertCount(1, $this->odooTransport->recorded);
    }

    #[Test]
    public function proposed_reasons_are_not_failed_statuses(): void
    {
        $normalizer = new OdooWriteResponseNormalizer;
        foreach (['not_in_preparation', 'locked', 'already_applied'] as $reason) {
            $result = $normalizer->normalize('bp_saas_set_name', [
                'result' => ['status' => 'proposed', 'reason' => $reason],
            ]);
            $this->assertSame('proposed', $result->outcome->value);
            $this->assertSame($reason, $result->reason);
        }
    }

    #[Test]
    public function transient_retries_reuse_request_id_in_http_bodies(): void
    {
        $fixture = $this->writeReadyFixture();
        $this->odooTransport->pushJson(503, []);
        $this->odooTransport->pushJson(503, []);
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'applied']]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateReadRow('Нова назва SaaS')]]);

        app(OdooNameWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);

        $writeBodies = array_values(array_filter(
            $this->odooTransport->recorded,
            static fn (array $row): bool => str_contains((string) $row['request']->getUri(), 'bp_saas_set_name'),
        ));
        $this->assertCount(3, $writeBodies);
        $ids = array_map(static function (array $row): string {
            $decoded = json_decode($row['body'], true);

            return (string) ($decoded['request_id'] ?? '');
        }, $writeBodies);
        $this->assertCount(1, array_unique($ids));
        $this->assertSame(3, (int) SourceWriteOperation::withoutWorkspaceScope()->latest()->first()?->attempts);
    }

    #[Test]
    public function other_workspace_user_cannot_push(): void
    {
        $fixture = $this->writeReadyFixture();
        $other = Workspace::query()->create(['name' => 'Other', 'is_default' => false]);
        $membership = $this->makeWorkspaceMembership($other);
        $role = $this->createRoleWithPermissions($other->id, 'Odoo other', [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]);
        $this->assignRoleToMembership($membership, $role);

        $result = app(OdooNameWriteBackService::class)->push($membership->user, $other, $fixture['product']);
        $this->assertSame('skipped', $result->kind);
        $this->assertSame('workspace_mismatch', $result->skipReason);
    }

    #[Test]
    public function real_resolver_builds_absolute_admin_product_url_for_status_write(): void
    {
        $fixture = $this->writeReadyFixture(withAdobeAccount: true);
        URL::forceRootUrl('https://platform.example');
        URL::forceScheme('https');

        $expected = 'https://platform.example/admin/products/'.$fixture['product']->getKey();
        $this->assertSame(
            $expected,
            app(OdooWriteBackSaasUrlResolver::class)->absoluteProductViewUrl($fixture['product']),
        );

        $result = app(OdooStatusWriteBackService::class)
            ->push($fixture['user'], $fixture['workspace'], $fixture['product'], dryRun: true);

        $this->assertSame('dry_run', $result->kind);
        $this->assertSame($expected, json_decode((string) $result->message, true)['saas_url']);
    }

    #[Test]
    public function saas_url_not_https_is_skipped_without_http(): void
    {
        $fixture = $this->writeReadyFixture(withAdobeAccount: true);
        $this->mock(OdooWriteBackSaasUrlResolver::class, function ($mock): void {
            $mock->shouldReceive('absoluteProductViewUrl')->andReturn('http://insecure.example/admin/products/demo');
        });

        $result = app(OdooStatusWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);
        $this->assertSame('skipped', $result->kind);
        $this->assertSame('saas_url_not_https', $result->skipReason);
        $this->assertSame([], $this->odooTransport->recorded);
    }

    #[Test]
    public function stale_pending_command_fails_only_old_rows(): void
    {
        $fixture = $this->writeReadyFixture();
        $record = SourceRecord::withoutWorkspaceScope()->where('product_id', $fixture['product']->id)->firstOrFail();

        SourceWriteOperation::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $fixture['product']->id,
            'external_id' => $record->external_id,
            'operation' => 'set_name',
            'request_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'old'),
            'status' => SourceWriteOperationStatus::Pending,
            'attempts' => 0,
            'requested_at' => now()->subMinutes(11),
        ]);

        SourceWriteOperation::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $fixture['product']->id,
            'external_id' => $record->external_id,
            'operation' => 'set_name',
            'request_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'fresh'),
            'status' => SourceWriteOperationStatus::Pending,
            'attempts' => 0,
            'requested_at' => now(),
        ]);

        $this->artisan('sources:odoo-fail-stale-write-operations')->assertSuccessful();

        $this->assertSame(1, SourceWriteOperation::withoutWorkspaceScope()->where('reason', 'pending_timeout')->count());
        $this->assertSame(1, SourceWriteOperation::withoutWorkspaceScope()->where('status', SourceWriteOperationStatus::Pending)->count());
    }

    #[Test]
    public function push_odoo_status_job_has_stable_unique_id(): void
    {
        $job = new PushOdooStatusJob(42);
        $this->assertSame('push-odoo-status:42', $job->uniqueId());
    }

    #[Test]
    public function http_422_is_recorded_as_rejected_http(): void
    {
        $fixture = $this->writeReadyFixture();
        $this->odooTransport->pushJson(422, []);

        app(OdooNameWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);

        $operation = SourceWriteOperation::withoutWorkspaceScope()->latest()->first();
        $this->assertSame('rejected_http', $operation->reason);
        $this->assertSame(1, (int) $operation->attempts);
    }

    #[Test]
    public function http_404_is_recorded_as_endpoint_missing(): void
    {
        $fixture = $this->writeReadyFixture();
        $this->odooTransport->pushJson(404, []);

        app(OdooNameWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);

        $operation = SourceWriteOperation::withoutWorkspaceScope()->latest()->first();
        $this->assertSame('endpoint_missing', $operation->reason);
    }

    #[Test]
    public function rejected_stale_refresh_matching_intended_becomes_unchanged(): void
    {
        $fixture = $this->writeReadyFixture();
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'rejected_stale', 'reason' => 'stale']]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateReadRow('Нова назва SaaS')]]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateReadRow('Нова назва SaaS')]]);

        app(OdooNameWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);

        $operation = SourceWriteOperation::withoutWorkspaceScope()->latest()->first();
        $this->assertSame(SourceWriteOperationStatus::Unchanged, $operation->status);
        $this->assertCount(3, $this->odooTransport->recorded);
    }

    #[Test]
    public function rejected_stale_with_human_edit_stays_stale_without_auto_retry(): void
    {
        $fixture = $this->writeReadyFixture();
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'rejected_stale', 'reason' => 'stale']]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateReadRow('Інша назва в Odoo')]]);

        app(OdooNameWriteBackService::class)->push($fixture['user'], $fixture['workspace'], $fixture['product']);

        $operation = SourceWriteOperation::withoutWorkspaceScope()->latest()->first();
        $this->assertSame(SourceWriteOperationStatus::RejectedStale, $operation->status);
        $this->assertCount(2, $this->odooTransport->recorded);
    }

    #[Test]
    public function category_formatter_puts_primary_first_and_empty_clears(): void
    {
        $multiline = OdooMagentoCategoryLinesFormatter::joinCategoryLines(
            ['20', '10'],
            ['20' => 'Root / Primary', '10' => 'Root / Child'],
        );
        $this->assertSame("Root / Primary\nRoot / Child", $multiline);
        $this->assertSame('', OdooMagentoCategoryLinesFormatter::joinCategoryLines([], []));
    }

    #[Test]
    public function bulk_write_back_action_limits_selection_to_twenty(): void
    {
        $this->assertSame(20, OdooWriteBackBulkAction::MAX_SELECTED_RECORDS);
    }

    #[Test]
    public function eligible_scheduler_dispatches_push_odoo_status_job(): void
    {
        Bus::fake([PushOdooStatusJob::class]);
        $fixture = $this->writeReadyFixture(withAdobeAccount: true);

        app(OdooPushStatusScheduler::class)->scheduleIfEligible($fixture['product']);

        Bus::assertDispatched(PushOdooStatusJob::class, function (PushOdooStatusJob $job) use ($fixture): bool {
            return $job->productId === (int) $fixture['product']->id;
        });
    }

    #[Test]
    public function push_odoo_status_job_swallows_odoo_errors(): void
    {
        $fixture = $this->writeReadyFixture(withAdobeAccount: true);
        $this->odooTransport->pushJson(503, []);
        $this->odooTransport->pushJson(503, []);
        $this->odooTransport->pushJson(503, []);

        $job = new PushOdooStatusJob((int) $fixture['product']->id);
        $job->handle(app(OdooStatusWriteBackService::class));

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function push_odoo_status_job_skips_ineligible_without_http(): void
    {
        $fixture = $this->writeReadyFixture();
        $settings = is_array($fixture['source']->settings) ? $fixture['source']->settings : [];
        $settings['write_scope'] = ['odoo_ids' => [999]];
        $fixture['source']->settings = $settings;
        $fixture['source']->save();

        $job = new PushOdooStatusJob((int) $fixture['product']->id);
        $job->handle(app(OdooStatusWriteBackService::class));
        $this->assertSame([], $this->odooTransport->recorded);
    }

    /**
     * @return array{source: DataSource, product: Product, user: User, workspace: Workspace, adobe_account?: ConnectorAccount}
     */
    private function writeReadyFixture(bool $withAdobeAccount = false): array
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
            'connector_definition_id' => $definitionId,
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

        config(['app.url' => 'https://cabinet.example']);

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

        $result = [
            'source' => $source->fresh(),
            'product' => $product,
            'user' => $user,
            'workspace' => $workspace,
        ];

        if ($withAdobeAccount) {
            $adobeDefinitionId = ConnectorDefinition::query()->where('code', 'adobe_commerce')->value('id');
            $result['adobe_account'] = ConnectorAccount::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'connector_definition_id' => $adobeDefinitionId,
                'name' => 'Adobe fixture',
                'auth_profile' => 'integration_token',
                'base_url' => 'https://magento.example',
                'is_enabled' => true,
                'credentials' => ['access_token' => 'fixture'],
                'settings' => [],
            ]);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function odooTemplateReadRow(string $name): array
    {
        return [
            'id' => 42,
            'name' => $name,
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
        ];
    }
}
