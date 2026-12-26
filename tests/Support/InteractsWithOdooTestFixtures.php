<?php

namespace Tests\Support;

use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Enums\DataSourceType;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\DataSource;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooSourceSettings;
use App\Support\Connectors\Transport\ConnectorHttpTransport;

trait InteractsWithOdooTestFixtures
{
    protected FakeOdooTransport $odooTransport;

    protected function bindFakeOdooTransport(): void
    {
        $this->odooTransport = new FakeOdooTransport;
        $this->app->instance(ConnectorHttpTransport::class, $this->odooTransport);
    }

    /**
     * @param  array<string, mixed>  $settingsOverrides
     */
    protected function odooSource(array $settingsOverrides = []): DataSource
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
            'name' => 'Odoo test '.uniqid(),
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'settings' => $settingsOverrides['account_settings'] ?? [],
            'credentials' => ['api_key' => 'fixture-key'],
        ]);

        unset($settingsOverrides['account_settings']);

        return DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-test-'.uniqid(),
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo test',
            'settings' => array_merge([
                'connector_account_id' => (string) $account->id,
                'intake_since' => '2026-12-15T00:00:00+00:00',
                'page_size' => 200,
            ], $settingsOverrides),
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }

    protected function connectorAccountFor(DataSource $source): ConnectorAccount
    {
        $settings = OdooSourceSettings::from($source);

        return ConnectorAccount::withoutWorkspaceScope()->findOrFail($settings->connectorAccountId);
    }
}
