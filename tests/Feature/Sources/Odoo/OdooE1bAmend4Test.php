<?php

namespace Tests\Feature\Sources\Odoo;

use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Filament\Pages\Sources\OdooNewProductsQueue;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooConnectionSetupService;
use App\Services\Sources\Odoo\OdooSourceSettings;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\UriInterface;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1bAmend4Test extends TestCase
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
     * @param  list<int>  $companyIds
     */
    private function accountWithCompanyIds(DataSource $source, array $companyIds): ConnectorAccount
    {
        $account = $this->connectorAccountFor($source);
        $settings = is_array($account->settings) ? $account->settings : [];
        $settings['company_ids'] = $companyIds;
        $settings['key_expires_at'] = $settings['key_expires_at'] ?? '2027-06-01';
        $account->settings = $settings;
        $account->save();

        return $account->fresh();
    }

    #[Test]
    public function create_card_modal_shows_ukrainian_field_labels(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);

        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: 'lbl-1',
            externalUid: null,
            parentExternalId: null,
            sku: 'LBL-SKU',
            barcode: '5900000000001',
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Label test', 'variant_count' => 1],
            snapshot: ['name' => 'Label test', 'variant_count' => 1, 'active' => true],
        ));

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', 'lbl-1')->firstOrFail();

        $component = Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->mountTableAction('create_card', $record);

        $modalHtml = $component->getMountedActionModalHtml();

        $this->assertStringContainsString(__('odoo.queue.fields.name'), $modalHtml);
        $this->assertStringContainsString(__('odoo.queue.fields.sku'), $modalHtml);
        $this->assertStringContainsString(__('odoo.queue.fields.barcode_ean'), $modalHtml);
        $this->assertStringNotContainsString('Barcode ean', $modalHtml);
        $this->assertStringNotContainsString('Sku', $modalHtml);
    }

    #[Test]
    public function save_and_verify_with_null_company_ids_preserves_existing_list(): void
    {
        $this->odooTransport->pushJson(200, ['result' => 1]);

        $source = $this->odooSource(['reading_verified' => true]);
        $workspace = $source->workspace;
        $account = $this->accountWithCompanyIds($source, [1, 2]);
        $manager = $this->manager($workspace);
        $settingsBefore = is_array($source->settings) ? $source->settings : [];
        $settingsBefore['custom_marker'] = 'keep-me';
        $source->settings = $settingsBefore;
        $source->save();

        app(OdooConnectionSetupService::class)->saveAndVerify(
            $manager,
            $workspace,
            'Odoo renamed',
            'https://odoo.example.com',
            null,
            '2027-06-01',
            null,
            null,
            (string) $account->id,
        );

        $freshAccount = $this->connectorAccountFor($source->fresh());
        $this->assertSame([1, 2], $freshAccount->settings['company_ids'] ?? null);
        $this->assertSame('keep-me', $source->fresh()->settings['custom_marker'] ?? null);
    }

    #[Test]
    public function save_and_verify_with_empty_company_ids_clears_list(): void
    {
        $this->odooTransport->pushJson(200, ['result' => 1]);

        $source = $this->odooSource(['reading_verified' => true]);
        $workspace = $source->workspace;
        $account = $this->accountWithCompanyIds($source, [1, 2]);
        $manager = $this->manager($workspace);

        app(OdooConnectionSetupService::class)->saveAndVerify(
            $manager,
            $workspace,
            $source->name,
            'https://odoo.example.com',
            null,
            '2027-06-01',
            null,
            [],
            (string) $account->id,
        );

        $this->assertSame([], $this->connectorAccountFor($source->fresh())->settings['company_ids'] ?? null);
    }

    #[Test]
    public function save_and_verify_with_company_ids_replaces_list(): void
    {
        $this->odooTransport->pushJson(200, ['result' => 1]);

        $source = $this->odooSource(['reading_verified' => true]);
        $workspace = $source->workspace;
        $account = $this->accountWithCompanyIds($source, [1, 2]);
        $manager = $this->manager($workspace);

        app(OdooConnectionSetupService::class)->saveAndVerify(
            $manager,
            $workspace,
            $source->name,
            'https://odoo.example.com',
            null,
            '2027-06-01',
            null,
            [3],
            (string) $account->id,
        );

        $this->assertSame([3], $this->connectorAccountFor($source->fresh())->settings['company_ids'] ?? null);
    }

    #[Test]
    public function connection_page_save_does_not_clear_company_ids(): void
    {
        $this->odooTransport->pushJson(200, ['result' => 1]);

        $source = $this->odooSource(['reading_verified' => true]);
        $workspace = $source->workspace;
        $account = $this->accountWithCompanyIds($source, [1, 2]);
        $manager = $this->manager($workspace);

        $settings = OdooSourceSettings::from($source);

        Livewire::actingAs($manager)
            ->test(ManageOdooDataSource::class)
            ->fillForm([
                'name' => 'Тільки нова назва',
                'base_url' => $account->base_url,
                'odoo_db' => is_array($account->settings) ? ($account->settings['odoo_db'] ?? '') : '',
                'key_expires_at' => $settings->keyExpiresAt ?? '2027-06-01',
            ])
            ->call('saveAndVerify')
            ->assertHasNoErrors();

        $this->assertSame([1, 2], $this->connectorAccountFor($source->fresh())->settings['company_ids'] ?? null);
    }
}
