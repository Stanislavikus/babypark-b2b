<?php

namespace Tests\Unit\Sources\Odoo;

use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooJson2Client;
use App\Services\Sources\Odoo\Write\OdooWriteCallException;
use App\Services\Sources\Odoo\Write\OdooWriteClient;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeOdooTransport;
use Tests\TestCase;

final class OdooWriteClientTest extends TestCase
{
    use RefreshDatabase;

    private const TRAP_API_KEY = 'write-trap-key-not-for-logs-abcdef';

    private FakeOdooTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->transport = new FakeOdooTransport;
        $this->app->instance(ConnectorHttpTransport::class, $this->transport);
    }

    #[Test]
    public function forbidden_method_is_blocked_before_transport(): void
    {
        $account = $this->writerAccount();

        $this->expectException(\InvalidArgumentException::class);
        app(OdooWriteClient::class)->call($account, 'write', ['ids' => [1]]);
        $this->assertSame([], $this->transport->recorded);
    }

    #[Test]
    public function auth_failure_does_not_echo_api_key(): void
    {
        $account = $this->writerAccount();
        $this->transport->pushJson(401, ['error' => self::TRAP_API_KEY]);

        try {
            app(OdooWriteClient::class)->call($account, OdooWriteClient::METHOD_SET_NAME, [
                'ids' => [],
                'request_id' => '00000000-0000-4000-8000-000000000001',
                'name' => 'x',
                'lang' => 'uk_UA',
                'expected_name' => '',
            ]);
            $this->fail('Expected auth exception.');
        } catch (OdooWriteCallException $exception) {
            $this->assertSame('auth', $exception->failureReason);
            $this->assertSame(1, $exception->attempts);
            $this->assertStringNotContainsString(self::TRAP_API_KEY, $exception->getMessage());
        }
    }

    #[Test]
    public function read_client_rejects_write_method_names(): void
    {
        $account = $this->writerAccount();

        $this->expectException(\InvalidArgumentException::class);
        app(OdooJson2Client::class)->call(
            $account,
            'product.template',
            OdooWriteClient::METHOD_SET_NAME,
            ['ids' => [1]],
        );
    }

    private function writerAccount(): ConnectorAccount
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
            'name' => 'writer',
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'settings' => ['role' => 'writer'],
            'credentials' => ['api_key' => self::TRAP_API_KEY],
        ]);
    }
}
