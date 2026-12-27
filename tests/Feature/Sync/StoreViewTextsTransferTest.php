<?php

namespace Tests\Feature\Sync;

use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncLiveOutcome;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsExportSetup;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\WorkspaceUser;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Services\Sync\AdobeProductExportSetupAuthorizationService;
use App\Services\Sync\AdobeProductExportSetupService;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\SyncConfigurationService;
use App\Services\Sync\SyncPreviewConfigurationSnapshotBuilder;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportLiveRunContext;
use App\Support\Connectors\AdobePaaS\AdobeStoreCommerceConfig;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Connectors\AdobePaaS\StoreView\AdobeProductStoreViewTextExecutor;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Sync\Exceptions\ConnectorExecutionConfigurationValidationException;
use App\Support\Sync\Live\SyncLiveConsequentialWriteGate;
use App\Support\Sync\Live\SyncLiveProductExecutionResult;
use App\Support\Sync\Preview\ProductExecutionAggregateBuilder;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

final class StoreViewTextsTransferTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private const array SHOPS = ['pl_shop' => 'en', 'de_shop' => 'de', 'ru_shop' => 'ru'];

    private ConnectorAccount $account;

    private SyncConfiguration $configuration;

    private User $actor;

    private Product $product;

    private RecordingConnectorHttpTransport $transport;

    /** @var array<string, array<string, string>> what each store view of the fake Magento holds, by attribute code */
    private array $magento = [];

    private bool $magentoIgnoresWrites = false;

    private bool $magentoRefuses = false;

    private int $entityId = 501;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
        $this->configureAdobeProductsExportSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);

        $workspace = $this->defaultWorkspace();
        $workspace->forceFill(['content_primary_locale' => 'uk', 'content_locales' => ['uk', 'ru', 'en', 'de']])->save();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
        ]);
        $this->account = $this->createConnectorAccount(overrides: ['store_code' => 'default']);
        $this->configuration = app(SyncConfigurationService::class)->create($this->account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));
        $this->publishAuthoritativeSnapshot($this->account, ['name', 'meta_title', 'meta_description', 'sku']);

        foreach (['name', 'meta_title', 'meta_description'] as $field) {
            app(FieldMappingMutationService::class)->confirm($this->account, $this->configuration->id, $this->productBinding($field)->id, $field);
        }

        // A tool shop: the rule knows no trade.
        $this->product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id, 'onec_guid' => (string) Str::uuid(), 'sku' => 'DRILL-1', 'name' => 'Дриль', 'is_active' => true,
        ]);
        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id, 'product_id' => $this->product->id, 'onec_guid' => (string) Str::uuid(), 'sku' => 'DRILL-1', 'is_active' => true,
        ]);
        ExternalRecordLink::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $this->account->id,
            'product_variant_id' => $variant->id,
            'external_identifier' => 'DRILL-1',
            'trust_origin' => ExternalRecordLinkTrustOrigin::MerchantConfirmed->value,
            'external_record_discriminator' => '501',
            'established_by_workspace_user_id' => WorkspaceUser::withoutGlobalScopes()->where('user_id', $this->actor->id)->value('id'),
            'established_at' => now(),
        ]);

        $this->transport = new RecordingConnectorHttpTransport(fn (ConnectorOutboundRequest $request): ConnectorHttpResult => $this->magento($request));
        $this->app->instance(ConnectorHttpTransport::class, $this->transport);
    }

    #[Test]
    public function each_shop_gets_only_the_texts_of_its_language(): void
    {
        $this->text(LocalizedProductField::Name, 'en', 'Drill');
        $this->text(LocalizedProductField::MetaTitle, 'en', 'Drill, 750 W');
        $this->text(LocalizedProductField::Name, 'de', 'Bohrmaschine');
        $this->chooseShops(self::SHOPS);

        $result = $this->transfer();

        $this->assertSame(SyncLiveOutcome::Synchronized, $result->outcome);
        $this->assertSame(['name' => 'Drill', 'meta_title' => 'Drill, 750 W'], $this->magento['pl_shop']);
        $this->assertSame(['name' => 'Bohrmaschine'], $this->magento['de_shop']);
        // Russian has no text: the shop is not even read, and no Ukrainian text is put there instead.
        $this->assertArrayNotHasKey('ru_shop', $this->magento);
        $this->assertSame(['product' => ['sku' => 'DRILL-1', 'name' => 'Bohrmaschine']], json_decode((string) $this->writes()['de_shop'], true));
    }

    #[Test]
    public function a_repeated_transfer_writes_nothing(): void
    {
        $this->text(LocalizedProductField::Name, 'en', 'Drill');
        $this->chooseShops(self::SHOPS);
        $this->transfer();
        $this->transport->recordedRequests = [];

        $result = $this->transfer();

        $this->assertSame([], $this->writes());
        $this->assertSame('store_view_texts_already_match', $result->findings[0]->context['reason_code']);
    }

    #[Test]
    public function an_empty_text_erases_nothing_in_the_shop(): void
    {
        $this->magento['pl_shop'] = ['name' => 'Drill', 'meta_title' => 'Written in Magento'];
        $this->text(LocalizedProductField::Name, 'en', 'Hammer drill');
        $this->chooseShops(self::SHOPS);

        $this->transfer();

        $this->assertSame(['name' => 'Hammer drill', 'meta_title' => 'Written in Magento'], $this->magento['pl_shop']);
    }

    #[Test]
    public function an_attribute_with_one_value_for_the_whole_magento_is_never_written(): void
    {
        $this->text(LocalizedProductField::Name, 'en', 'Drill');
        $this->text(LocalizedProductField::MetaTitle, 'en', 'Drill, 750 W');
        $this->chooseShops(self::SHOPS);

        $this->transfer(metaTitleScope: 'global');

        $this->assertSame(['name' => 'Drill'], $this->magento['pl_shop']);
    }

    #[Test]
    public function a_write_that_magento_did_not_keep_is_reported_as_partial(): void
    {
        $this->magentoIgnoresWrites = true;
        $this->text(LocalizedProductField::Name, 'en', 'Drill');
        $this->chooseShops(self::SHOPS);

        $result = $this->transfer();

        $this->assertSame(SyncLiveOutcome::Partial, $result->outcome);
        $this->assertSame('store_view_write_unverified', $result->findings[0]->context['reason_code']);
    }

    #[Test]
    public function a_refusal_of_magento_is_told_apart_from_a_lost_write(): void
    {
        $this->magentoRefuses = true;
        $this->text(LocalizedProductField::Name, 'en', 'Drill');
        $this->chooseShops(self::SHOPS);

        $this->assertSame('store_view_write_rejected', $this->transfer()->findings[0]->context['reason_code']);
    }

    #[Test]
    public function another_product_under_the_same_sku_is_not_touched(): void
    {
        $this->entityId = 999;
        $this->text(LocalizedProductField::Name, 'en', 'Drill');
        $this->chooseShops(self::SHOPS);

        $this->assertSame(SyncLiveOutcome::Partial, $this->transfer()->outcome);
        $this->assertSame([], $this->writes());
    }

    #[Test]
    public function nothing_is_sent_when_no_shop_is_chosen_or_the_transfer_was_stopped(): void
    {
        $this->text(LocalizedProductField::Name, 'en', 'Drill');
        $this->assertSame([], $this->transfer()->findings);

        $this->chooseShops(self::SHOPS);
        $this->assertSame('store_view_write_gate_closed', $this->transfer(gateOpen: false)->findings[0]->context['reason_code']);
        $this->assertSame([], $this->writes());
    }

    #[Test]
    public function the_languages_of_the_shops_are_offered_and_survive_a_change_of_the_attribute_set(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsExportSetup::class, ['account' => $this->account->id])
            ->mountAction('storeViewLanguages')
            // Polish is not a language of the company, so nothing is offered for that shop.
            ->assertSchemaStateSet(['pl_shop' => null, 'de_shop' => 'de', 'ru_shop' => 'ru'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        app(AdobeProductExportSetupService::class)->persistValidatedAttributeSet($this->account, 4);

        $payload = $this->configuration->refresh()->connectorExecutionConfiguration()->payload();
        $this->assertSame(4, $payload['attribute_set_id']);
        $this->assertEqualsCanonicalizing(['de_shop' => 'de', 'ru_shop' => 'ru'], $payload['store_view_locales']);
    }

    #[Test]
    public function a_language_the_company_does_not_use_is_refused(): void
    {
        $this->expectException(ConnectorExecutionConfigurationValidationException::class);

        $this->chooseShops(['pl_shop' => 'pl']);
    }

    /** @param array<string, string> $shops */
    private function chooseShops(array $shops): void
    {
        app(AdobeProductExportSetupAuthorizationService::class)
            ->saveStoreViewLocales($this->actor, $this->account->workspace_id, $this->account->id, $shops);
    }

    private function text(LocalizedProductField $field, string $locale, string $text): void
    {
        app(ProductLocalizedValueWriter::class)->set($this->product, $field, $locale, $text, LocalizedValueOrigin::Manual, actorId: $this->actor->id);
    }

    private function transfer(string $metaTitleScope = 'store', bool $gateOpen = true): SyncLiveProductExecutionResult
    {
        $snapshot = app(SyncPreviewConfigurationSnapshotBuilder::class)->build($this->configuration->refresh(), SyncSemanticOperation::Export);
        $aggregate = app(ProductExecutionAggregateBuilder::class)
            ->buildForProductIds($this->account->workspace_id, [(string) $this->product->id], $snapshot)[0];
        $scopes = ['name' => 'store', 'meta_title' => $metaTitleScope, 'meta_description' => 'store'];
        $attributes = [];

        foreach ($scopes as $code => $scope) {
            $attributes[$code] = new AdobeAttributeMetadata(count($attributes) + 1, $code, 'text', $scope, []);
        }

        return app(AdobeProductStoreViewTextExecutor::class)->executeAfterProduct(
            $aggregate,
            $snapshot,
            new AdobeProductExportSemanticResult(findings: [], operations: [
                new AdobeProductExportSemanticOperation('simple_product', ['variant_id' => $aggregate->variants[0]->variantId, 'attribute_set_id' => 4]),
            ]),
            new SyncLiveProductExecutionResult(SyncLiveOutcome::Synchronized, []),
            true,
            new AdobeProductExportLiveRunContext(
                $this->account->workspace_id,
                $this->account->id,
                new AdobeProductExportExecutionMetadata(4, [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']], $attributes),
                new AdobeStoreCommerceConfig('UAH', 'kgs'),
            ),
            new class($gateOpen) implements SyncLiveConsequentialWriteGate
            {
                public function __construct(private bool $open) {}

                public function permitsConsequentialWrite(): bool
                {
                    return $this->open;
                }

                public function permitsProductExecution(): bool
                {
                    return $this->open;
                }
            },
        );
    }

    /** @return array<string, string> body of the write by store view */
    private function writes(): array
    {
        $writes = [];

        foreach ($this->transport->recordedRequests as $request) {
            if ($request->request->getMethod() !== 'GET') {
                $writes[$this->shop($request)] = (string) $request->request->getBody();
            }
        }

        return $writes;
    }

    private function shop(ConnectorOutboundRequest $request): string
    {
        preg_match('#/rest/([^/]+)/#', (string) $request->request->getUri(), $matches);

        return $matches[1];
    }

    private function magento(ConnectorOutboundRequest $request): ConnectorHttpResult
    {
        $uri = (string) $request->request->getUri();
        $shop = $this->shop($request);

        if (str_contains($uri, '/store/storeConfigs')) {
            return $this->answer([
                ['code' => 'default', 'locale' => 'uk_UA'],
                ['code' => 'pl_shop', 'locale' => 'pl_PL'],
                ['code' => 'de_shop', 'locale' => 'de_DE'],
                ['code' => 'ru_shop', 'locale' => 'ru_RU'],
            ]);
        }

        if (str_contains($uri, '/store/storeViews')) {
            return $this->answer([
                ['id' => 1, 'code' => 'default', 'name' => 'Main', 'is_active' => 1],
                ['id' => 0, 'code' => 'admin', 'name' => 'Admin', 'is_active' => 1],
                ['id' => 2, 'code' => 'pl_shop', 'name' => 'Sklep', 'is_active' => 1],
                ['id' => 3, 'code' => 'de_shop', 'name' => 'Laden', 'is_active' => 1],
                ['id' => 4, 'code' => 'ru_shop', 'name' => 'Магазин', 'is_active' => 1],
                ['id' => 5, 'code' => 'old_shop', 'name' => 'Closed', 'is_active' => 0],
            ]);
        }

        if (str_contains($uri, '/attribute-sets/sets/list')) {
            return $this->answer(['items' => [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']]]);
        }

        if (! str_contains($uri, '/V1/products/DRILL-1')) {
            return new ConnectorHttpResult(404, [], '{}');
        }

        if ($request->request->getMethod() === 'PUT') {
            if ($this->magentoRefuses) {
                return new ConnectorHttpResult(400, [], '{"message":"The \\"Manufacturer\\" attribute value is empty."}');
            }

            $sent = json_decode((string) $request->request->getBody(), true)['product'];

            if (! $this->magentoIgnoresWrites) {
                $this->magento[$shop] = [
                    ...($this->magento[$shop] ?? []),
                    ...(isset($sent['name']) ? ['name' => $sent['name']] : []),
                    ...array_column($sent['custom_attributes'] ?? [], 'value', 'attribute_code'),
                ];
            }

            return $this->answer($sent);
        }

        $texts = $this->magento[$shop] ?? [];

        return $this->answer([
            'id' => $this->entityId,
            'sku' => 'DRILL-1',
            'type_id' => 'simple',
            'name' => $texts['name'] ?? 'Дриль',
            'custom_attributes' => array_map(
                static fn (string $code, string $value): array => ['attribute_code' => $code, 'value' => $value],
                array_keys(array_diff_key($texts, ['name' => true])),
                array_values(array_diff_key($texts, ['name' => true])),
            ),
        ]);
    }

    private function answer(array $body): ConnectorHttpResult
    {
        return new ConnectorHttpResult(200, [], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
