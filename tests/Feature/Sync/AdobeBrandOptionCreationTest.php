<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductLifecycleStatus;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageSyncFieldOptionMappings;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\Brand;
use App\Models\ChannelOptionCreation;
use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\AdobeBrandOptionCreationResult;
use App\Services\Sync\AdobeBrandOptionCreationService;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\ConnectorAccountOperationLock;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

final class AdobeBrandOptionCreationTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesBrandFixtures;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private const array PERMISSIONS = [
        WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        WorkspacePermissions::VIEW_SYNC_MAPPINGS,
        WorkspacePermissions::MANAGE_SYNC_MAPPINGS,
        WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
        WorkspacePermissions::RUN_SYNC_LIVE,
        WorkspacePermissions::MANAGE_WORKSPACE_ACCESS,
    ];

    private Workspace $workspace;

    private ConnectorAccount $account;

    private SyncConfiguration $configuration;

    private FieldMapping $carseats;

    private FieldMapping $strollers;

    private User $staff;

    /** @var array<array-key, string> Admin labels of the options in Magento */
    private array $options = ['994' => 'Chicco'];

    /** @var array<array-key, string> labels that differ in the store view */
    private array $storeLabels = [];

    private int $postStatus = 200;

    /** The write reaches Magento, but no answer comes back. */
    private bool $postLosesAnswer = false;

    private bool $postSaves = true;

    private bool $optionsReadable = true;

    /** Runs while the new pair is being checked against Magento. */
    private ?\Closure $whileMapping = null;

    private RecordingConnectorHttpTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);

        $this->workspace = $this->defaultWorkspace();
        $this->account = $this->createConnectorAccount($this->workspace);
        $this->configuration = app(SyncConfigurationService::class)->create($this->account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));
        $this->publishAuthoritativeSnapshotWithOptions($this->account, [
            'manufacturer' => [['value' => '994', 'label' => 'Chicco']],
        ]);
        $this->carseats = $this->brandMapping(9, 'Carseats');
        $this->strollers = $this->brandMapping(10, 'Strollers');
        $this->staff = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->staff, self::PERMISSIONS);
        $this->transport = $this->fakeMagento();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function a_confirmed_brand_is_added_once_and_mapped_in_every_attribute_set(): void
    {
        $medivon = $this->brandFixture($this->workspace, 'Medivon');
        $lineage = $this->manufacturerLineage();

        $result = $this->create($medivon);

        $this->assertSame(['Medivon'], $result->created);
        $this->assertSame([], $result->refused);
        $this->assertSame(2, $result->mapped);
        $this->assertSame([['option' => ['label' => 'Medivon', 'sort_order' => 0, 'is_default' => false]]], $this->writes());
        $this->assertStringContainsString('/rest/all/V1/products/attributes/manufacturer/options', $this->writeUris()[0]);

        foreach ([$this->carseats, $this->strollers] as $mapping) {
            $this->assertSame(
                [(string) $medivon->id => '1001'],
                $mapping->optionMappings()->pluck('external_option_value', 'internal_option_key')->all(),
            );
        }

        $entry = ChannelOptionCreation::withoutWorkspaceScope()->sole();
        $this->assertSame(ChannelOptionCreation::CREATED, $entry->status);
        $this->assertSame('1001', $entry->external_option_value);
        $this->assertSame($this->staff->id, $entry->requested_by_user_id);

        $known = AdobeProductAttributeOptionLineage::withoutWorkspaceScope()->sole();
        $this->assertSame([$lineage->id, '1001', 'Medivon'], [
            $known->adobe_product_attribute_lineage_id, $known->provider_option_id, $known->default_label,
        ]);

        $this->create($medivon);
        $this->assertCount(1, $this->writes());
    }

    #[Test]
    public function a_value_magento_already_has_is_mapped_without_a_write(): void
    {
        $chicco = $this->brandFixture($this->workspace, 'CHICCO');
        $this->options['995'] = 'internal-name';
        $this->storeLabels['995'] = 'Zazu';
        $zazu = $this->brandFixture($this->workspace, 'ZAZU');

        $result = $this->create($chicco, $zazu);

        $this->assertSame([], $result->created);
        $this->assertSame(['CHICCO', 'ZAZU'], $result->found);
        $this->assertSame([], $this->writes());
        $this->assertEqualsCanonicalizing(
            ['994', '995'],
            $this->carseats->optionMappings()->pluck('external_option_value')->all(),
        );
    }

    #[Test]
    public function a_pair_the_merchant_chose_is_not_replaced(): void
    {
        $medivon = $this->brandFixture($this->workspace, 'Medivon');
        FieldOptionMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'field_mapping_id' => $this->strollers->id,
            'internal_option_key' => $medivon->id,
            'external_option_value' => '994',
        ]);

        $this->assertSame(1, $this->create($medivon)->mapped);
        $this->assertSame(['994'], $this->strollers->optionMappings()->pluck('external_option_value')->all());
    }

    #[Test]
    public function a_lost_answer_is_settled_by_reading_magento_again(): void
    {
        $this->postLosesAnswer = true;
        $result = $this->create(
            $this->brandFixture($this->workspace, 'Medivon'),
            $this->brandFixture($this->workspace, 'Overmax'),
        );

        // The first write is found in Magento; after the silence nothing more is written.
        $this->assertSame(['Medivon'], $result->created);
        $this->assertSame(['Overmax' => 'magento_unavailable'], $result->refused);
        $this->assertCount(1, $this->writes());
    }

    #[Test]
    public function a_request_magento_may_still_finish_is_not_sent_again(): void
    {
        $medivon = $this->brandFixture($this->workspace, 'Medivon');
        $this->postLosesAnswer = true;
        $this->postSaves = false;

        $this->assertSame(['Medivon' => 'result_unknown'], $this->create($medivon)->refused);
        $this->assertSame(ChannelOptionCreation::SENT, ChannelOptionCreation::withoutWorkspaceScope()->sole()->status);
        $this->assertSame(['Medivon' => 'result_unknown'], $this->create($medivon)->refused);
        $this->assertCount(1, $this->writes());

        // Magento finished late: the value is mapped, not added twice.
        $late = $this->options;
        $this->options['1001'] = 'Medivon';
        $this->assertSame(['Medivon'], $this->create($medivon)->found);
        $this->assertCount(1, $this->writes());
        $this->assertFalse(ChannelOptionCreation::withoutWorkspaceScope()->where('status', ChannelOptionCreation::SENT)->exists());

        // Another value never appeared, so it can be sent again after the waiting time.
        $this->options = $late;
        $overmax = $this->brandFixture($this->workspace, 'Overmax');
        $this->create($overmax);
        $this->travel(AdobeBrandOptionCreationService::UNRESOLVED_MINUTES + 1)->minutes();
        $this->postLosesAnswer = false;
        $this->postSaves = true;
        $this->assertSame(['Overmax'], $this->create($overmax)->created);
        $this->assertCount(3, $this->writes());
    }

    #[Test]
    public function a_pair_the_merchant_chooses_meanwhile_is_not_replaced(): void
    {
        $medivon = $this->brandFixture($this->workspace, 'Medivon');
        $this->whileMapping = function () use ($medivon): void {
            foreach ([$this->carseats, $this->strollers] as $mapping) {
                FieldOptionMapping::withoutWorkspaceScope()->firstOrCreate([
                    'workspace_id' => $this->workspace->id,
                    'field_mapping_id' => $mapping->id,
                    'internal_option_key' => $medivon->id,
                ], ['external_option_value' => '994']);
            }
        };

        $result = $this->create($medivon);

        $this->assertSame(['Medivon'], $result->created);
        $this->assertSame(0, $result->mapped);
        $this->assertSame(['994'], $this->carseats->optionMappings()->pluck('external_option_value')->all());
        $this->assertSame(['994'], $this->strollers->optionMappings()->pluck('external_option_value')->all());
    }

    /** @return array<string, array{int, string, int}> */
    public static function refusals(): array
    {
        return [
            'no access stops the batch' => [401, 'magento_no_access', 1],
            'server error stops the batch' => [503, 'result_unknown', 1],
            'one rejected value does not stop others' => [400, 'magento_rejected', 2],
        ];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_refused_write_maps_nothing(int $status, string $reason, int $writes): void
    {
        $this->postStatus = $status;
        $this->postSaves = false;

        $result = $this->create(
            $this->brandFixture($this->workspace, 'Medivon'),
            $this->brandFixture($this->workspace, 'Overmax'),
        );

        $this->assertSame($reason, $result->refused['Medivon']);
        $this->assertCount(2, $result->refused);
        $this->assertCount($writes, $this->writes());
        $this->assertSame(0, FieldOptionMapping::withoutWorkspaceScope()->count());
        $this->assertSame(
            [$reason === 'result_unknown' ? ChannelOptionCreation::SENT : ChannelOptionCreation::FAILED],
            ChannelOptionCreation::withoutWorkspaceScope()->distinct()->pluck('status')->all(),
        );
    }

    #[Test]
    public function nothing_is_written_when_the_current_list_is_not_readable(): void
    {
        $this->optionsReadable = false;

        $result = $this->create($this->brandFixture($this->workspace, 'Medivon'));

        $this->assertSame(['Medivon' => 'magento_unavailable'], $result->refused);
        $this->assertSame([], $this->writes());
    }

    #[Test]
    public function equal_names_are_left_to_the_merchant(): void
    {
        $this->options = ['1' => 'Medivon', '2' => 'medivon '];

        $result = $this->create(
            $this->brandFixture($this->workspace, 'Medivon'),
            $this->brandFixture($this->workspace, 'Baby Safe'),
            $this->brandFixture($this->workspace, 'Baby  Safe'),
        );

        $this->assertSame('several_equal_options', $result->refused['Medivon']);
        $this->assertSame(['several_equal_brands'], array_values(array_diff_key($result->refused, ['Medivon' => true])));
        $this->assertCount(1, $this->writes());
    }

    #[Test]
    public function a_running_transfer_is_not_interrupted(): void
    {
        $lock = Cache::lock(ConnectorAccountOperationLock::cacheKey($this->account->id), 60);
        $lock->get();

        $this->assertSame(
            ['Medivon' => 'account_busy'],
            $this->create($this->brandFixture($this->workspace, 'Medivon'))->refused,
        );
        $this->assertSame(0, $this->transport->sendCount);
        $lock->release();
    }

    #[Test]
    public function permission_to_change_magento_is_required(): void
    {
        $medivon = $this->brandFixture($this->workspace, 'Medivon');
        $this->staff = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->staff, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::VIEW_SYNC_MAPPINGS,
            WorkspacePermissions::MANAGE_SYNC_MAPPINGS,
        ]);

        Livewire::actingAs($this->staff)
            ->test(ManageSyncFieldOptionMappings::class, $this->pageParameters())
            ->assertActionHidden('createMissingBrands');

        $this->expectException(AuthorizationException::class);
        $this->create($medivon);
    }

    #[Test]
    public function only_a_brand_field_can_add_values(): void
    {
        $medivon = $this->brandFixture($this->workspace, 'Medivon');
        $this->carseats->forceFill(['field_binding_id' => $this->productVariantBinding('color')->id])->save();
        $this->carseats = $this->carseats->fresh();

        $this->expectException(AuthorizationException::class);
        $this->create($medivon);
    }

    #[Test]
    public function the_merchant_confirms_the_list_on_the_page(): void
    {
        $medivon = $this->brandFixture($this->workspace, 'Medivon');
        $unused = $this->brandFixture($this->workspace, 'Unused');
        $this->brandFixture($this->workspace, 'Chicco');
        $this->brandFixture($this->workspace, 'Closed', active: false);

        // A draft is sent to the channel too, an archived product is not.
        foreach ([[$medivon, ProductLifecycleStatus::Draft], [$unused, ProductLifecycleStatus::Archived]] as [$brand, $status]) {
            Product::withoutWorkspaceScope()->create([
                'workspace_id' => $this->workspace->id,
                'onec_guid' => (string) Str::uuid(),
                'sku' => 'M-'.$status->value,
                'name' => 'Product',
                'brand_id' => $brand->id,
                'lifecycle_status' => $status,
            ]);
        }

        $this->assertSame(
            [(string) $medivon->id => 1, (string) $unused->id => 0],
            array_map(
                static fn (array $brand): int => $brand['products'],
                app(AdobeBrandOptionCreationService::class)->missingBrands($this->carseats, ['Chicco']),
            ),
        );

        Livewire::actingAs($this->staff)
            ->test(ManageSyncFieldOptionMappings::class, $this->pageParameters())
            ->mountAction('createMissingBrands')
            ->assertActionDataSet(['brand_ids' => [$medivon->id]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified(__('sync_option_mappings.create_brands.done', ['count' => 1]));

        $this->assertContains('Medivon', $this->options);
        $this->assertNotContains('Unused', $this->options);
    }

    private function create(Brand ...$brands): AdobeBrandOptionCreationResult
    {
        return app(AdobeBrandOptionCreationService::class)->create(
            $this->staff,
            $this->workspace,
            $this->account,
            $this->carseats,
            array_map(static fn (Brand $brand): string => (string) $brand->id, $brands),
        );
    }

    /** @return array<string, string> */
    private function pageParameters(): array
    {
        return [
            'account' => $this->account->id,
            'configuration' => $this->configuration->id,
            'mapping' => $this->carseats->id,
        ];
    }

    private function brandMapping(int $providerSetId, string $name): FieldMapping
    {
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $this->account->id,
            'connector_schema_source_id' => app(ConnectorDiscoverySourceResolver::class)->resolve($this->account)->id,
            'provider_attribute_set_id' => $providerSetId,
            'name' => $name,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        return FieldMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $this->configuration->id,
            'field_binding_id' => $this->productBinding('brand')->id,
            'external_field_key' => 'manufacturer',
            'adobe_product_attribute_set_id' => $set->id,
        ]);
    }

    private function manufacturerLineage(): AdobeProductAttributeLineage
    {
        return AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $this->account->id,
            'connector_schema_source_id' => app(ConnectorDiscoverySourceResolver::class)->resolve($this->account)->id,
            'provider_attribute_id' => 83,
            'last_external_field_key' => 'manufacturer',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function writes(): array
    {
        return array_map(
            static fn (ConnectorOutboundRequest $sent): array => json_decode((string) $sent->request->getBody(), true),
            $this->sentWrites(),
        );
    }

    /** @return list<string> */
    private function writeUris(): array
    {
        return array_map(static fn (ConnectorOutboundRequest $sent): string => (string) $sent->request->getUri(), $this->sentWrites());
    }

    /** @return list<ConnectorOutboundRequest> */
    private function sentWrites(): array
    {
        return array_values(array_filter(
            $this->transport->recordedRequests,
            static fn (ConnectorOutboundRequest $sent): bool => $sent->request->getMethod() !== 'GET',
        ));
    }

    private function fakeMagento(): RecordingConnectorHttpTransport
    {
        $transport = new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $outbound): ConnectorHttpResult {
            $path = $outbound->request->getUri()->getPath();

            if ($outbound->request->getMethod() === 'POST') {
                if ($this->postSaves) {
                    $label = json_decode((string) $outbound->request->getBody(), true)['option']['label'];
                    $this->options[(string) (1000 + count($this->options))] = $label;
                }

                if ($this->postLosesAnswer) {
                    throw new ConnectorTransportException(TransportFailureReason::Timeout);
                }

                return $this->magentoReply('id', $this->postStatus);
            }

            if (str_contains($path, '/attribute-sets/sets/list')) {
                return $this->magentoReply(['items' => [
                    ['attribute_set_id' => 9, 'attribute_set_name' => 'Carseats'],
                    ['attribute_set_id' => 10, 'attribute_set_name' => 'Strollers'],
                ]]);
            }

            $isAdmin = str_contains($path, '/rest/all/');
            $items = [['label' => ' ', 'value' => '']];

            foreach ($this->options as $id => $label) {
                $items[] = ['value' => (string) $id, 'label' => $isAdmin ? $label : ($this->storeLabels[$id] ?? $label)];
            }

            if (str_contains($path, '/attribute-sets/')) {
                ($this->whileMapping ?? static fn () => null)();

                return $this->magentoReply([[
                    'attribute_id' => 83,
                    'attribute_code' => 'manufacturer',
                    'frontend_input' => 'select',
                    'scope' => 'global',
                    'is_required' => false,
                    'options' => $items,
                ]]);
            }

            return $this->optionsReadable ? $this->magentoReply($items) : $this->magentoReply([], 503);
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
    }

    private function magentoReply(mixed $body, int $status = 200): ConnectorHttpResult
    {
        return new ConnectorHttpResult($status, [], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
