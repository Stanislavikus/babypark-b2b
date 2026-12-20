<?php

namespace Tests\Unit\Sources\Odoo;

use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\OdooJson2Client;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeOdooTransport;
use Tests\TestCase;

final class OdooJson2ClientTest extends TestCase
{
    use RefreshDatabase;

    private const TRAP_API_KEY = 'trap-api-key-must-not-leak-xyzzy';

    private FakeOdooTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);

        $this->transport = new FakeOdooTransport;
        $this->app->instance(ConnectorHttpTransport::class, $this->transport);
    }

    #[Test]
    public function auth_failure_does_not_echo_api_key(): void
    {
        $account = $this->account();

        $this->transport->pushJson(401, ['error' => self::TRAP_API_KEY]);

        try {
            app(OdooJson2Client::class)->call($account, 'product.template', 'search_count', ['domain' => []]);
            $this->fail('Expected auth exception.');
        } catch (OdooAuthException $exception) {
            $this->assertStringNotContainsString(self::TRAP_API_KEY, $exception->getMessage());
        }
    }

    #[Test]
    public function forbidden_field_is_blocked_before_transport(): void
    {
        $account = $this->account();

        $this->expectException(\InvalidArgumentException::class);
        app(OdooJson2Client::class)->call(
            $account,
            'product.template',
            'search_read',
            ['fields' => ['standard_price'], 'domain' => []],
        );

        $this->assertSame([], $this->transport->recorded);
    }

    #[Test]
    public function recorded_requests_never_contain_forbidden_field_names(): void
    {
        $account = $this->account();
        $this->transport->pushJson(200, []);

        app(OdooJson2Client::class)->call(
            $account,
            'product.template',
            'search_read',
            [
                'domain' => [],
                'fields' => ['id', 'name', 'default_code', 'barcode', 'active', 'write_date', 'create_date', 'categ_id', 'weight', 'volume', 'uom_id', 'type', 'list_price', 'product_variant_count'],
            ],
        );

        $joined = implode("\n", $this->transport->allRequestBodies());
        $this->assertStringNotContainsString('standard_price', $joined);
        $this->assertStringNotContainsString('seller', $joined);
    }

    #[Test]
    public function client_rejects_search_read_without_fields_before_transport(): void
    {
        $account = $this->account();

        try {
            app(OdooJson2Client::class)->call($account, 'product.template', 'search_read', ['domain' => []]);
            $this->fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            $this->assertSame([], $this->transport->recorded);
        }
    }

    public function sends_database_header_when_configured(): void
    {
        $account = $this->account();
        $account->settings = ['odoo_db' => 'saas_test'];
        $account->save();

        $this->transport->pushJson(200, 0);

        app(OdooJson2Client::class)->call($account, 'product.template', 'search_count', ['domain' => []]);

        $headers = $this->transport->recorded[0]['request']->getHeaders();
        $this->assertSame(['saas_test'], $headers['X-Odoo-Database'] ?? null);
    }

    private function account(): ConnectorAccount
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

        return ConnectorAccount::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_definition_id' => $definition->id,
            'name' => 'Odoo',
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'credentials' => ['api_key' => self::TRAP_API_KEY],
        ]);
    }
}
