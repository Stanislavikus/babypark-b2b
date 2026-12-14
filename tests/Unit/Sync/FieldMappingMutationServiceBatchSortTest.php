<?php

namespace Tests\Unit\Sync;

use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
use App\Support\Sync\Exceptions\FieldMappingConflictException;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\TestCase;

class FieldMappingMutationServiceBatchSortTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seedFieldDefinitions();
        $this->configureSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Import],
        ]);
    }

    #[Test]
    public function apply_batch_executes_remove_before_confirm_when_actions_arrive_reversed(): void
    {
        [$account, $configuration, $binding, $set] = $this->scopedFixture('c_strollers_color', 10);

        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'color');
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color', $set->id);

        $service->applyBatch($account, $configuration->id, [
            [
                'type' => 'confirm',
                'field_binding_id' => $binding->id,
                'external_field_key' => 'c_strollers_color',
                'adobe_product_attribute_set_id' => $set->id,
            ],
            [
                'type' => 'remove',
                'field_binding_id' => $binding->id,
                'external_field_key' => 'color',
                'adobe_product_attribute_set_id' => null,
            ],
        ]);

        $this->assertSame(1, FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->count());
    }

    #[Test]
    public function apply_batch_rejects_i3_violation_without_partial_writes(): void
    {
        [$account, $configuration, $colorBinding, $set] = $this->scopedFixture('c_strollers_color', 10);
        $descriptionBinding = $this->productBinding('description');
        $this->membership($account, $set, 'color');
        $this->publishAuthoritativeSnapshot($account, ['color', 'c_strollers_color']);

        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $colorBinding->id, 'color');
        $service->confirm($account, $configuration->id, $colorBinding->id, 'c_strollers_color', $set->id);
        $service->confirm($account, $configuration->id, $descriptionBinding->id, 'color', $set->id);

        $revisionBefore = $configuration->fresh()->configuration_revision;

        try {
            $service->applyBatch($account, $configuration->id, [
                [
                    'type' => 'remove',
                    'field_binding_id' => $colorBinding->id,
                    'external_field_key' => 'c_strollers_color',
                    'adobe_product_attribute_set_id' => $set->id,
                ],
            ]);
            $this->fail('Expected I3 conflict on batch remove of scoped overlay.');
        } catch (FieldMappingConflictException) {
            // expected
        }

        $this->assertSame($revisionBefore, $configuration->fresh()->configuration_revision);
        $this->assertSame(3, FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->count());
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: FieldBinding, 3: AdobeProductAttributeSet}
     */
    private function scopedFixture(string $externalKey, int $providerSetId): array
    {
        $account = $this->createSyncSupportAccount();
        $configuration = $this->createProductsSyncConfiguration($account);
        $binding = $this->productVariantBinding('color');
        $set = $this->attributeSet($account, $providerSetId, 'Set '.$providerSetId);
        $this->membership($account, $set, $externalKey);
        $this->publishAuthoritativeSnapshot($account, ['color', $externalKey, 'sku']);

        return [$account, $configuration, $binding, $set];
    }

    private function attributeSet(ConnectorAccount $account, int $providerId, string $name): AdobeProductAttributeSet
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        return AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => $providerId,
            'name' => $name,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function membership(
        ConnectorAccount $account,
        AdobeProductAttributeSet $set,
        string $externalKey,
    ): void {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => abs(crc32($externalKey)),
            'last_external_field_key' => $externalKey,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'adobe_product_attribute_lineage_id' => $lineage->id,
            'adobe_product_attribute_set_id' => $set->id,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
