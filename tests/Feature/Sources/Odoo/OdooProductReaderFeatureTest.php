<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Enums\DataSourceType;
use App\Enums\SourceRecordIntakeState;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeOdooTransport;
use Tests\TestCase;

final class OdooProductReaderFeatureTest extends TestCase
{
    use RefreshDatabase;

    private FakeOdooTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);

        $this->transport = new FakeOdooTransport;
        $this->app->instance(ConnectorHttpTransport::class, $this->transport);
    }

    #[Test]
    public function first_read_stores_baseline_for_catalog_before_intake_boundary(): void
    {
        $fixture = json_decode(
            file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/01_simple_template.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $source = $this->odooSource();

        $this->transport->pushJson(200, $fixture['response']);
        $this->transport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $record = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_id', '101')
            ->firstOrFail();

        $this->assertSame(SourceRecordIntakeState::Baseline, $record->intake_state);
    }

    #[Test]
    public function dry_run_does_not_create_records(): void
    {
        $fixture = json_decode(
            file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/01_simple_template.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $source = $this->odooSource();
        $this->transport->pushJson(200, $fixture['response']);
        $this->transport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, true);

        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->count());
    }

    private function odooSource(): DataSource
    {
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();

        $definition = ConnectorDefinition::query()->firstOrCreate(
            ['code' => 'odoo'],
            [
                'name' => 'Odoo',
                'direction' => ConnectorDirection::Both,
                'status' => ConnectorDefinitionStatus::Draft,
            ],
        );

        $account = ConnectorAccount::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_definition_id' => $definition->id,
            'name' => 'Odoo',
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'credentials' => ['api_key' => 'fixture-key'],
        ]);

        return DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-fixture-source',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
            'settings' => [
                'connector_account_id' => (string) $account->id,
                'intake_since' => '2026-12-15T00:00:00+00:00',
            ],
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }
}
