<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\UserRole;
use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\User;
use App\Support\Connectors\Transport\ConnectorDestinationKind;
use App\Support\Connectors\Transport\ConnectorDestinationResolver;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\ValidatedConnectorDestination;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\UriInterface;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Support\CreatesOdooWriteReadyFixtures;
use Tests\TestCase;

final class OdooKeysPageTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use CreatesOdooWriteReadyFixtures;
    use RefreshDatabase;

    private const NEW_KEY = 'test-key-not-real-new';

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->bindFakeOdooTransport();
        $this->app->instance(ConnectorDestinationResolver::class, new class implements ConnectorDestinationResolver
        {
            public function resolveAndValidate(UriInterface $uri, ConnectorTransportDeadline $deadline): ValidatedConnectorDestination
            {
                return new ValidatedConnectorDestination(ConnectorDestinationKind::DnsHostname, 'https', $uri->getHost(), 443, null);
            }
        });

        $this->manager = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->defaultWorkspace(), $this->manager, [
            WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function a_key_refused_for_reading_leaves_the_working_connection_untouched(): void
    {
        $ready = $this->readySource();
        $this->odooTransport->pushJson(403, []);

        Livewire::actingAs($this->manager)
            ->test(ManageOdooDataSource::class)
            ->set('data.api_key', self::NEW_KEY)
            ->set('data.key_expires_at', '2027-06-30')
            ->call('saveAndVerify')
            ->assertNotified(__('odoo.connection.notifications.key_replace_failed'))
            ->assertSet('data.api_key', null);

        $source = DataSource::withoutWorkspaceScope()->findOrFail($ready['source']->id);
        $reader = ConnectorAccount::withoutWorkspaceScope()->findOrFail($ready['reader']->id);
        $this->assertSame('test-key-not-real-reader-1', $reader->credentials['api_key']);
        $this->assertSame('2027-03-01', $reader->settings['key_expires_at']);
        $this->assertTrue($source->is_active);
        $this->assertTrue($source->settings['reading_verified']);
    }

    #[Test]
    public function an_accepted_read_key_replaces_the_old_one_and_reading_stays_on(): void
    {
        $ready = $this->readySource();
        $this->odooTransport->pushJson(200, ['result' => 7]);

        Livewire::actingAs($this->manager)
            ->test(ManageOdooDataSource::class)
            ->set('data.api_key', self::NEW_KEY)
            ->set('data.key_expires_at', '2027-06-30')
            ->call('saveAndVerify')
            ->assertHasNoErrors();

        $reader = ConnectorAccount::withoutWorkspaceScope()->findOrFail($ready['reader']->id);
        $this->assertSame(self::NEW_KEY, $reader->credentials['api_key']);
        $this->assertSame('2027-06-30', $reader->settings['key_expires_at']);
        $this->assertTrue(DataSource::withoutWorkspaceScope()->findOrFail($ready['source']->id)->is_active);
        $this->assertCount(1, $this->odooTransport->recorded, 'the new key is checked once');
    }

    #[Test]
    public function a_refused_write_key_keeps_the_working_write_key(): void
    {
        $ready = $this->readySource();
        $this->odooTransport->pushJson(403, []);

        Livewire::actingAs($this->manager)
            ->test(ManageOdooDataSource::class)
            ->set('data.write_api_key', self::NEW_KEY)
            ->set('data.write_key_expires_at', '2027-06-30')
            ->call('saveAndVerifyWriteKey')
            ->assertNotified(__('odoo.write.notifications.key_kept'));

        $writer = ConnectorAccount::withoutWorkspaceScope()->findOrFail($ready['writer']->id);
        $settings = DataSource::withoutWorkspaceScope()->findOrFail($ready['source']->id)->settings;
        $this->assertSame('test-key-not-real-writer-1', $writer->credentials['api_key']);
        $this->assertTrue($settings['writing_verified']);
        $this->assertTrue($settings['write_enabled']);
    }

    #[Test]
    public function a_missing_write_date_is_reported_on_that_field_only(): void
    {
        $this->readySource();

        Livewire::actingAs($this->manager)
            ->test(ManageOdooDataSource::class)
            ->set('data.key_expires_at', null)
            ->set('data.write_api_key', self::NEW_KEY)
            ->set('data.write_key_expires_at', null)
            ->call('saveAndVerifyWriteKey')
            ->assertHasErrors(['data.write_key_expires_at'])
            ->assertHasNoErrors(['data.key_expires_at']);

        $this->assertSame([], $this->odooTransport->recorded);
    }

    #[Test]
    public function each_section_has_its_own_button_that_works(): void
    {
        $ready = $this->readySource();
        $this->odooTransport->pushJson(200, ['result' => 7]);

        Livewire::actingAs($this->manager)
            ->test(ManageOdooDataSource::class)
            ->assertSee(__('odoo.connection.sections.reading'))
            ->assertSee(__('odoo.connection.actions.verify_reading'))
            ->assertSee(__('odoo.write.actions.verify_write'))
            ->assertDontSee('test-key-not-real-reader-1')
            ->callAction(TestAction::make('verifyReading')->schemaComponent('reading'))
            ->assertHasNoErrors();

        $this->assertTrue(DataSource::withoutWorkspaceScope()->findOrFail($ready['source']->id)->is_active);
        $this->assertCount(1, $this->odooTransport->recorded);
    }

    /**
     * @return array{source: DataSource, reader: ConnectorAccount, writer: ConnectorAccount}
     */
    private function readySource(): array
    {
        $ready = $this->createOdooWriteReadySource([42]);
        $ready['source']->forceFill(['is_active' => true])->save();
        $ready['reader']->forceFill([
            'base_url' => 'https://odoo.example.com',
            'settings' => ['odoo_db' => 'test_db', 'key_expires_at' => '2027-03-01'],
        ])->save();
        $ready['writer']->forceFill([
            'settings' => ['role' => 'writer', 'odoo_db' => 'test_db', 'key_expires_at' => '2027-03-01'],
        ])->save();

        return $ready;
    }
}
