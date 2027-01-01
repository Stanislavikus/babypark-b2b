<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\ViewProduct;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\SourceWriteOperation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooConnectionChecker;
use App\Services\Sources\Odoo\OdooConnectionSetupService;
use App\Services\Sources\Odoo\OdooWriterConnectionSetupService;
use App\Services\Sources\Odoo\Write\OdooNameWriteBackService;
use App\Services\Sources\Odoo\Write\OdooProductWriteBackReadModel;
use App\Services\Sources\Odoo\Write\OdooWriteCallException;
use App\Services\Sources\Odoo\Write\OdooWriteClient;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Support\CreatesOdooWriteReadyFixtures;
use Tests\TestCase;

/**
 * E-3a AMEND 2 (B3, B4): the "Odoo" block on the product card and write-key / read-key isolation.
 */
final class OdooE3aAmend2UiAndKeysTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use CreatesOdooWriteReadyFixtures;
    use RefreshDatabase;

    private const RETRY_NAME = 'wire:click="retryOdooNameWriteBack"';

    private const RETRY_STATUS = 'wire:click="retryOdooStatusWriteBack"';

    private const READER_KEY_1 = 'test-key-not-real-reader-1';

    private const READER_KEY_2 = 'test-key-not-real-reader-2';

    private const WRITER_KEY_1 = 'test-key-not-real-writer-1';

    private const WRITER_KEY_2 = 'test-key-not-real-writer-2';

    private Workspace $workspace;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->bindFakeOdooTransport();

        $this->workspace = $this->defaultWorkspace();
        $this->manager = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->manager, [
            WorkspacePermissions::MANAGE_PRODUCTS,
            WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    // ---------------------------------------------------------------------
    // B3. Block "Odoo" on the product card
    // ---------------------------------------------------------------------

    #[Test]
    public function block_shows_only_the_last_ten_operations_newest_first(): void
    {
        [$product, $record] = $this->linkedProduct();

        for ($i = 1; $i <= 12; $i++) {
            $this->operation($record, SourceWriteOperationType::SetStatus, SourceWriteOperationStatus::Applied, $i, reason: sprintf('marker_row_%02d', $i));
        }

        $rows = app(OdooProductWriteBackReadModel::class)->forProduct($product)['operations'];
        $this->assertCount(10, $rows);
        $this->assertSame(
            array_map(static fn (int $i): string => sprintf('marker_row_%02d', $i), range(12, 3)),
            array_column($rows, 'reason'),
            'newest first, rows 01 and 02 are cut off',
        );

        Livewire::actingAs($this->manager)
            ->test(ViewProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee(['marker_row_12', 'marker_row_07', 'marker_row_03'])
            ->assertDontSee('marker_row_02')
            ->assertDontSee('marker_row_01');
    }

    #[Test]
    public function retry_is_offered_only_for_failed_or_stale_operation_of_a_type_and_never_after_success(): void
    {
        [$product, $record] = $this->linkedProduct();

        // only successful operations: no retry button at all
        $this->operation($record, SourceWriteOperationType::SetName, SourceWriteOperationStatus::Applied, 1);
        $this->operation($record, SourceWriteOperationType::SetStatus, SourceWriteOperationStatus::Unchanged, 2);
        $page = fn () => Livewire::actingAs($this->manager)->test(ViewProduct::class, ['record' => $product->getRouteKey()]);
        $page()->assertDontSeeHtml(self::RETRY_NAME)->assertDontSeeHtml(self::RETRY_STATUS);

        // a failed status write: only the status retry appears
        $this->operation($record, SourceWriteOperationType::SetStatus, SourceWriteOperationStatus::Failed, 3, reason: 'transport');
        $page()->assertSeeHtml(self::RETRY_STATUS)->assertDontSeeHtml(self::RETRY_NAME);

        // a stale rejected name write: the name retry appears too
        $this->operation($record, SourceWriteOperationType::SetName, SourceWriteOperationStatus::RejectedStale, 4, reason: 'stale');
        $page()->assertSeeHtml(self::RETRY_NAME)->assertSeeHtml(self::RETRY_STATUS);

        // later successes of each type take the buttons away again (old failures do not matter any more)
        $this->operation($record, SourceWriteOperationType::SetName, SourceWriteOperationStatus::Applied, 5);
        $this->operation($record, SourceWriteOperationType::SetStatus, SourceWriteOperationStatus::Applied, 6);
        $page()->assertDontSeeHtml(self::RETRY_NAME)->assertDontSeeHtml(self::RETRY_STATUS);

        // non-retryable results never offer a retry: pending, proposed, rejected_invalid
        $this->operation($record, SourceWriteOperationType::SetName, SourceWriteOperationStatus::Proposed, 7, reason: 'locked');
        $this->operation($record, SourceWriteOperationType::SetStatus, SourceWriteOperationStatus::RejectedInvalid, 8, reason: 'invalid');
        $page()->assertDontSeeHtml(self::RETRY_NAME)->assertDontSeeHtml(self::RETRY_STATUS);
    }

    #[Test]
    public function block_is_hidden_without_manage_permission_or_without_an_odoo_link(): void
    {
        [$product] = $this->linkedProduct();
        $viewer = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $viewer, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $unlinked = $this->createPlainProduct($this->workspace, 'NOT-LINKED');

        // "Стара назва Odoo" is the known Odoo name: it is rendered only inside the Odoo block
        Livewire::actingAs($this->manager)
            ->test(ViewProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee('Стара назва Odoo');
        Livewire::actingAs($viewer)
            ->test(ViewProduct::class, ['record' => $product->getRouteKey()])
            ->assertDontSee('Стара назва Odoo');
        Livewire::actingAs($this->manager)
            ->test(ViewProduct::class, ['record' => $unlinked->getRouteKey()])
            ->assertDontSee('Стара назва Odoo');

        $this->assertFalse(app(OdooProductWriteBackReadModel::class)->isVisible($unlinked));
        $this->assertTrue(app(OdooProductWriteBackReadModel::class)->isVisible($product));
    }

    #[Test]
    public function name_push_from_the_card_sends_nothing_when_name_already_equals_the_known_odoo_name(): void
    {
        [$product, $record] = $this->linkedProduct(localName: 'Стара назва Odoo');
        $this->operation($record, SourceWriteOperationType::SetName, SourceWriteOperationStatus::Failed, 1, reason: 'transport');

        Livewire::actingAs($this->manager)
            ->test(ViewProduct::class, ['record' => $product->getRouteKey()])
            ->assertSeeHtml(self::RETRY_NAME)
            ->call('retryOdooNameWriteBack')
            ->assertNotified();

        $this->assertSame([], $this->odooTransport->recorded, 'nothing to send: zero HTTP');
        $this->assertSame(1, SourceWriteOperation::withoutWorkspaceScope()->count(), 'and no new journal row');
    }

    #[Test]
    public function stale_name_is_never_forced_and_a_manual_retry_rereads_the_expected_name(): void
    {
        [$product, $record] = $this->linkedProduct();

        // 1st push: Odoo says the name changed under us; the reader re-reads it (a human edited it in Odoo)
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'rejected_stale', 'reason' => 'stale']]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateRow('Інша назва в Odoo')]]);
        app(OdooNameWriteBackService::class)->push($this->manager, $this->workspace, $product);

        $stale = SourceWriteOperation::withoutWorkspaceScope()->latest()->firstOrFail();
        $this->assertSame(SourceWriteOperationStatus::RejectedStale, $stale->status);
        $this->assertSame('Стара назва Odoo', $stale->expected_name, 'first attempt was made against the old name');
        $this->assertCount(2, $this->odooTransport->recorded, 'write + one re-read, no automatic retry');
        $this->assertSame('Інша назва в Odoo', $record->fresh()->source_snapshot['name']);

        // the card now offers the manual retry
        $page = Livewire::actingAs($this->manager)->test(ViewProduct::class, ['record' => $product->getRouteKey()]);
        $page->assertSeeHtml(self::RETRY_NAME);

        // manual retry: the NEW expected_name goes out, not the old one
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'applied']]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateRow('Нова назва SaaS')]]);
        $page->call('retryOdooNameWriteBack');

        $writeBodies = array_values(array_filter(
            $this->odooTransport->recorded,
            static fn (array $row): bool => str_contains((string) $row['request']->getUri(), 'bp_saas_set_name'),
        ));
        $this->assertCount(2, $writeBodies);
        $this->assertSame('Стара назва Odoo', json_decode($writeBodies[0]['body'], true)['expected_name']);
        $this->assertSame('Інша назва в Odoo', json_decode($writeBodies[1]['body'], true)['expected_name']);
        $this->assertNotSame(
            json_decode($writeBodies[0]['body'], true)['request_id'],
            json_decode($writeBodies[1]['body'], true)['request_id'],
            'a manual retry is a new operation with its own request_id',
        );
    }

    #[Test]
    public function operator_dry_run_command_resolves_the_workspace_and_sends_nothing(): void
    {
        [$product] = $this->linkedProduct();

        $this->artisan('sources:odoo-write-back', ['--product' => [(string) $product->id], '--only' => 'name'])
            ->expectsOutputToContain('dry_run')
            ->assertSuccessful();

        $this->assertSame([], $this->odooTransport->recorded, 'dry run: zero HTTP');
        $this->assertSame(0, SourceWriteOperation::withoutWorkspaceScope()->count(), 'dry run: zero journal rows');
    }

    // ---------------------------------------------------------------------
    // B4. Write key isolation
    // ---------------------------------------------------------------------

    #[Test]
    public function reader_and_writer_keys_live_in_separate_connector_accounts(): void
    {
        $ready = $this->createOdooWriteReadySource([42]);

        $this->assertNotSame((string) $ready['reader']->id, (string) $ready['writer']->id);
        $this->assertSame(self::READER_KEY_1, $ready['reader']->credentials['api_key']);
        $this->assertSame(self::WRITER_KEY_1, $ready['writer']->credentials['api_key']);
        $this->assertSame('writer', $ready['writer']->settings['role']);

        $sourceSettings = DataSource::withoutWorkspaceScope()->findOrFail($ready['source']->id)->settings;
        $this->assertSame((string) $ready['writer']->id, $sourceSettings['write_connector_account_id']);
        $this->assertSame((string) $ready['reader']->id, $sourceSettings['connector_account_id']);
        $this->assertStringNotContainsString(self::WRITER_KEY_1, json_encode($sourceSettings, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::READER_KEY_1, json_encode($sourceSettings, JSON_THROW_ON_ERROR));

        // at rest the keys are encrypted, not readable in the database
        foreach (DB::table('connector_accounts')->pluck('credentials') as $raw) {
            $this->assertStringNotContainsString(self::WRITER_KEY_1, (string) $raw);
            $this->assertStringNotContainsString(self::READER_KEY_1, (string) $raw);
        }
    }

    #[Test]
    public function replacing_the_write_key_keeps_the_read_key_and_reads_keep_using_it(): void
    {
        $ready = $this->createOdooWriteReadySource([42]);
        $writerId = (string) $ready['writer']->id;
        $readerId = (string) $ready['reader']->id;

        // replace the WRITE key through the real setup service (probe goes out with the new write key)
        $this->odooTransport->pushJson(200, $this->probeConfirmedReply());
        $result = app(OdooWriterConnectionSetupService::class)->saveAndVerifyWriteKey(
            $this->manager,
            $this->workspace,
            $ready['source'],
            $ready['reader'],
            self::WRITER_KEY_2,
            '2027-06-30',
        );

        $this->assertTrue($result['ok']);
        $this->assertSame($writerId, (string) $result['account']->id, 'the same writer account is updated, no new one');
        $this->assertSame('bearer '.self::WRITER_KEY_2, $this->lastAuthorizationHeader());

        $reader = ConnectorAccount::withoutWorkspaceScope()->findOrFail($readerId);
        $writer = ConnectorAccount::withoutWorkspaceScope()->findOrFail($writerId);
        $this->assertSame(self::READER_KEY_1, $reader->credentials['api_key'], 'read key untouched');
        $this->assertSame(self::WRITER_KEY_2, $writer->credentials['api_key']);

        // an Odoo READ after the replacement still goes out with the OLD read key from the reader account
        $this->odooTransport->pushJson(200, ['result' => 7]);
        $check = app(OdooConnectionChecker::class)->check($reader);
        $this->assertSame('ok', $check->status);
        $this->assertSame('bearer '.self::READER_KEY_1, $this->lastAuthorizationHeader());
        $this->assertStringNotContainsString(self::WRITER_KEY_2, $this->lastAuthorizationHeader());
    }

    #[Test]
    public function only_the_one_id_per_call_reply_confirms_the_write_key(): void
    {
        $ready = $this->createOdooWriteReadySource([42]);
        $setup = app(OdooWriterConnectionSetupService::class);

        $this->odooTransport->pushJson(200, $this->probeConfirmedReply());
        $this->assertTrue($setup->probeWriter($ready['writer']));

        $this->odooTransport->pushJson(200, ['status' => 'rejected_invalid', 'reason' => 'name_empty']);
        $this->assertFalse($setup->probeWriter($ready['writer']));

        $this->odooTransport->pushJson(403, []);
        $this->assertFalse($setup->probeWriter($ready['writer']), 'the read key is refused by Odoo');
    }

    #[Test]
    public function name_is_sent_again_after_it_was_changed_back_in_odoo(): void
    {
        [$product, $record] = $this->linkedProduct();

        $this->odooTransport->pushJson(200, ['id' => 42, 'status' => 'applied', 'reason' => null, 'applied_name' => 'Нова назва SaaS', 'replayed' => false]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateRow('Нова назва SaaS')]]);
        app(OdooNameWriteBackService::class)->push($this->manager, $this->workspace, $product);

        $operation = SourceWriteOperation::withoutWorkspaceScope()->firstOrFail();
        $this->assertSame(SourceWriteOperationStatus::Applied, $operation->status);
        $this->assertSame('Нова назва SaaS', $operation->applied_value);

        $record->refresh();
        $record->source_snapshot = [...$record->source_snapshot, 'name' => 'Назва оператора'];
        $record->save();

        $this->odooTransport->pushJson(200, ['id' => 42, 'status' => 'proposed', 'reason' => 'already_applied', 'applied_name' => 'Назва оператора', 'replayed' => false]);
        $result = app(OdooNameWriteBackService::class)->push($this->manager, $this->workspace, $product->fresh());

        $this->assertSame(SourceWriteOperationStatus::Proposed, $result->status);
        $this->assertSame('already_applied', $result->operation?->reason);
    }

    #[Test]
    public function write_back_interface_is_translated_for_every_locale(): void
    {
        $sources = implode("\n", array_map(static fn (string $path): string => (string) file_get_contents(base_path($path)), [
            'app/Services/Sources/Odoo/Write/OdooWriteOperationPresenter.php',
            'app/Filament/Resources/ProductResource/Support/OdooWriteBackBulkAction.php',
            'app/Filament/Resources/ProductResource/Pages/Concerns/InteractsWithOdooWriteBackRetries.php',
            'resources/views/filament/products/odoo-write-back-panel.blade.php',
        ]));
        preg_match_all("/__\\('(odoo\\.[a-z_.]+)'/", $sources, $matches);
        $this->assertGreaterThan(20, count(array_unique($matches[1])));

        foreach (['uk', 'ru', 'en'] as $locale) {
            $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);

            foreach (array_unique($matches[1]) as $key) {
                $this->assertArrayHasKey($key, $lines, $locale.': '.$key);
            }
        }
    }

    #[Test]
    public function replacing_the_read_key_keeps_the_write_key_and_writes_keep_using_it(): void
    {
        $ready = $this->createOdooWriteReadySource([42]);
        [$product] = $this->linkedProduct($ready);
        $writerId = (string) $ready['writer']->id;

        // replace the READ key through the real service (the trial check goes out with the new read key)
        $this->odooTransport->pushJson(200, ['result' => 7]);
        $result = app(OdooConnectionSetupService::class)->verifyAndReplaceApiKey(
            $this->manager,
            $this->workspace,
            $ready['source'],
            $ready['reader'],
            self::READER_KEY_2,
        );

        $this->assertSame('ok', $result['check']->status);
        $this->assertSame('bearer '.self::READER_KEY_2, $this->lastAuthorizationHeader());
        $this->assertSame(self::READER_KEY_2, ConnectorAccount::withoutWorkspaceScope()->findOrFail($ready['reader']->id)->credentials['api_key']);
        $this->assertSame(self::WRITER_KEY_1, ConnectorAccount::withoutWorkspaceScope()->findOrFail($writerId)->credentials['api_key'], 'write key untouched');

        // a name write now uses the WRITE key for the write and the (new) READ key for the re-read
        $before = count($this->odooTransport->recorded);
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'applied']]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateRow('Нова назва SaaS')]]);
        app(OdooNameWriteBackService::class)->push($this->manager, $this->workspace, $product);

        $calls = array_slice($this->odooTransport->recorded, $before);
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('bp_saas_set_name', (string) $calls[0]['request']->getUri());
        $this->assertSame('bearer '.self::WRITER_KEY_1, $calls[0]['request']->getHeaderLine('Authorization'));
        $this->assertStringContainsString('read', (string) $calls[1]['request']->getUri());
        $this->assertSame('bearer '.self::READER_KEY_2, $calls[1]['request']->getHeaderLine('Authorization'));
    }

    #[Test]
    public function keys_never_appear_in_logs_exceptions_journal_or_settings(): void
    {
        $logged = [];
        $this->app['events']->listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });

        $ready = $this->createOdooWriteReadySource([42]);
        [$product] = $this->linkedProduct($ready);
        $keys = [self::READER_KEY_1, self::WRITER_KEY_1, self::WRITER_KEY_2, self::READER_KEY_2];

        // 1. Odoo answers a name write with a body that echoes the key back (must be logged without the key)
        $writerKeyNow = ConnectorAccount::withoutWorkspaceScope()->findOrFail($ready['writer']->id)->credentials['api_key'];
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'applied', 'echo' => $writerKeyNow]]);
        $this->odooTransport->pushJson(200, ['result' => [$this->odooTemplateRow('Нова назва SaaS')]]);
        $pushed = app(OdooNameWriteBackService::class)->push($this->manager, $this->workspace, $product);
        $this->assertNotNull($pushed->operation);

        // 2. the low-level write client fails with 401: exception text, previous exception and trace are key-free
        $this->odooTransport->pushJson(401, []);
        $writer = ConnectorAccount::withoutWorkspaceScope()->findOrFail($ready['writer']->id);
        try {
            app(OdooWriteClient::class)->call($writer, OdooWriteClient::METHOD_SET_NAME, [
                'ids' => [42],
                'request_id' => (string) Str::uuid(),
                'name' => 'x',
                'lang' => 'uk_UA',
                'expected_name' => '',
            ], 'test_db');
            $this->fail('401 must raise OdooWriteCallException');
        } catch (OdooWriteCallException $exception) {
            $dump = $exception->getMessage()."\n".$exception->getPrevious()?->getMessage()."\n".$exception->getTraceAsString();
            foreach ($keys as $key) {
                $this->assertStringNotContainsString($key, $dump);
            }
        }

        // 3. (write is switched off by a failed key check, so this goes last) write key rejected by Odoo (401) while replacing it
        $this->odooTransport->pushJson(401, []);
        $failed = app(OdooWriterConnectionSetupService::class)->saveAndVerifyWriteKey(
            $this->manager,
            $this->workspace,
            $ready['source'],
            $ready['reader'],
            self::WRITER_KEY_2,
            '2027-06-30',
        );
        $this->assertFalse($failed['ok']);

        // 4. read key rejected by Odoo (403) while replacing it
        $this->odooTransport->pushJson(403, []);
        app(OdooConnectionSetupService::class)->verifyAndReplaceApiKey(
            $this->manager,
            $this->workspace,
            $ready['source'],
            $ready['reader'],
            self::READER_KEY_2,
        );

        $this->assertNotSame([], $logged, 'the flows above do write log lines, so this check is not vacuous');
        $this->assertStringContainsString('credential material', implode("\n", $logged), 'echoed-key case was really logged');

        $everythingStored = json_encode([
            'logs' => $logged,
            'journal' => SourceWriteOperation::withoutWorkspaceScope()->get()->toArray(),
            'sources' => DataSource::withoutWorkspaceScope()->get()->toArray(),
            'result' => [
                $failed['data_source']->toArray(),
                $failed['account']->toArray(),
            ],
        ], JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);

        foreach ($keys as $key) {
            $this->assertStringNotContainsString($key, $everythingStored, 'key leaked: '.$key);
        }
        foreach (DB::table('connector_accounts')->pluck('credentials') as $raw) {
            foreach ($keys as $key) {
                $this->assertStringNotContainsString($key, (string) $raw, 'plain key in connector_accounts.credentials');
            }
        }
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    /**
     * @param  array{source: DataSource, reader: ConnectorAccount, writer: ConnectorAccount}|null  $ready
     * @return array{0: Product, 1: SourceRecord}
     */
    private function linkedProduct(?array $ready = null, string $localName = 'Нова назва SaaS'): array
    {
        $ready ??= $this->createOdooWriteReadySource([42], settingsOverrides: ['field_map' => ['prep_state' => 'x_prep_state']]);
        $product = $this->createPlainProduct($this->workspace, 'E3A2-'.Str::upper(Str::random(6)), $localName);
        $record = $this->linkProductToOdooTemplate($ready['source'], $product, 42);

        return [$product, $record];
    }

    private function operation(
        SourceRecord $record,
        SourceWriteOperationType $type,
        SourceWriteOperationStatus $status,
        int $minutesAfterStart,
        ?string $reason = null,
    ): SourceWriteOperation {
        return SourceWriteOperation::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $record->workspace_id,
            'data_source_id' => $record->data_source_id,
            'source_record_id' => $record->id,
            'product_id' => $record->product_id,
            'external_id' => $record->external_id,
            'operation' => $type,
            'request_id' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', (string) Str::uuid()),
            'state_version' => $type === SourceWriteOperationType::SetStatus ? $minutesAfterStart : null,
            'status' => $status,
            'reason' => $reason,
            'attempts' => 1,
            'requested_at' => now()->subHours(3)->addMinutes($minutesAfterStart),
            'completed_at' => $status === SourceWriteOperationStatus::Pending ? null : now()->subHours(3)->addMinutes($minutesAfterStart),
        ]);
    }

    /** Real reply of the Odoo module to a valid write key called without a card id (22.12.2026). */
    private function probeConfirmedReply(): array
    {
        return ['id' => null, 'request_id' => null, 'status' => 'rejected_invalid', 'reason' => 'one_id_per_call'];
    }

    private function lastAuthorizationHeader(): string
    {
        $last = end($this->odooTransport->recorded);

        return $last['request']->getHeaderLine('Authorization');
    }

    /**
     * @return array<string, mixed>
     */
    private function odooTemplateRow(string $name): array
    {
        return [
            'id' => 42,
            'name' => $name,
            'x_prep_state' => 'prep',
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
