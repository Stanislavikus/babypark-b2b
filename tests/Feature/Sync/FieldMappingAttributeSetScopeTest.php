<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\SyncConfiguration;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
use App\Support\Sync\Exceptions\FieldMappingConflictException;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\TestCase;

class FieldMappingAttributeSetScopeTest extends TestCase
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
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);
    }

    #[Test]
    public function second_global_mapping_for_same_binding_is_rejected(): void
    {
        $account = $this->createSyncSupportAccount();
        $configuration = $this->createProductsSyncConfiguration($account);
        $binding = $this->productVariantBinding('color');
        $this->publishAuthoritativeSnapshot($account, ['color', 'c_strollers_color']);

        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'color');

        $this->expectException(FieldMappingConflictException::class);
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color');
    }

    #[Test]
    public function global_plus_set_scoped_mapping_for_same_binding_is_accepted(): void
    {
        [$account, $configuration, $binding, $set] = $this->scopedFixture('c_strollers_color', 10);

        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'color');
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color', $set->id);

        $this->assertSame(2, FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->where('field_binding_id', $binding->id)
            ->count());
    }

    #[Test]
    public function sku_with_set_scope_is_rejected(): void
    {
        [$account, $configuration, , $set] = $this->scopedFixture('c_placeholder', 4);
        $binding = $this->productVariantBinding('sku');

        $this->expectException(FieldMappingValidationException::class);
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $binding->id,
            'sku',
            $set->id,
        );
    }

    #[Test]
    public function change_scope_preserves_mapping_id_and_option_rows(): void
    {
        [$account, $configuration, $binding, $setA, $setB] = $this->twoSetFixture('c_strollers_color', 10, 4);
        $service = app(FieldMappingMutationService::class);

        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color');
        $mapping = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->sole();
        $configuration = $configuration->fresh();
        $revisionBefore = $configuration->configuration_revision;

        FieldOptionMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $configuration->workspace_id,
            'field_mapping_id' => $mapping->id,
            'internal_option_key' => 'blue',
            'external_option_value' => '5491',
        ]);

        $service->changeScope(
            $account,
            $configuration->id,
            $binding->id,
            'c_strollers_color',
            fromAdobeProductAttributeSetId: null,
            toAdobeProductAttributeSetId: $setA->id,
        );

        $mapping->refresh();
        $this->assertSame($mapping->id, FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->sole()->id);
        $this->assertSame($setA->id, $mapping->adobe_product_attribute_set_id);
        $this->assertDatabaseHas('field_option_mappings', [
            'field_mapping_id' => $mapping->id,
            'internal_option_key' => 'blue',
        ]);
        $this->assertNotSame($revisionBefore, $configuration->fresh()->configuration_revision);
    }

    #[Test]
    public function batch_operation_applies_multiple_scope_changes_in_one_revision(): void
    {
        [$account, $configuration, $binding, $setA, $setB] = $this->twoSetFixture('c_strollers_color', 10, 4);
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color');
        $revisionBefore = $configuration->fresh()->configuration_revision;

        $service->applyBatch($account, $configuration->id, [
            [
                'type' => 'change_scope',
                'field_binding_id' => $binding->id,
                'external_field_key' => 'c_strollers_color',
                'from_adobe_product_attribute_set_id' => null,
                'to_adobe_product_attribute_set_id' => $setA->id,
            ],
            [
                'type' => 'confirm',
                'field_binding_id' => $binding->id,
                'external_field_key' => 'c_strollers_color',
                'adobe_product_attribute_set_id' => $setB->id,
            ],
        ]);

        $this->assertSame(2, FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->count());
        $this->assertNotSame($revisionBefore, $configuration->fresh()->configuration_revision);
    }

    #[Test]
    public function replace_removes_option_mappings_cascade(): void
    {
        [$account, $configuration, $binding, $set] = $this->scopedFixture('c_strollers_color', 10);
        $this->membership($account, $set, 'color');
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color', 'color']);
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color', $set->id);

        $mapping = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->sole();

        FieldOptionMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $configuration->workspace_id,
            'field_mapping_id' => $mapping->id,
            'internal_option_key' => 'pink',
            'external_option_value' => '1',
        ]);

        $service->replace(
            $account,
            $configuration->id,
            $binding->id,
            'c_strollers_color',
            newExternalFieldKey: 'color',
            adobeProductAttributeSetId: $set->id,
        );

        $this->assertDatabaseMissing('field_option_mappings', ['field_mapping_id' => $mapping->id]);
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

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: FieldBinding, 3: AdobeProductAttributeSet, 4: AdobeProductAttributeSet}
     */
    private function twoSetFixture(string $externalKey, int $providerA, int $providerB): array
    {
        $account = $this->createSyncSupportAccount();
        $configuration = $this->createProductsSyncConfiguration($account);
        $binding = $this->productVariantBinding('color');
        $setA = $this->attributeSet($account, $providerA, 'Set A');
        $setB = $this->attributeSet($account, $providerB, 'Set B');
        $lineage = $this->lineage($account, $externalKey);
        $this->membershipForLineage($account, $setA, $lineage);
        $this->membershipForLineage($account, $setB, $lineage);
        $this->publishAuthoritativeSnapshot($account, [$externalKey]);

        return [$account, $configuration, $binding, $setA, $setB];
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
        $this->membershipForLineage($account, $set, $this->lineage($account, $externalKey));
    }

    private function lineage(ConnectorAccount $account, string $externalKey): AdobeProductAttributeLineage
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $providerAttributeId = abs(crc32($externalKey));

        return AdobeProductAttributeLineage::withoutWorkspaceScope()->firstOrCreate(
            [
                'workspace_id' => $account->workspace_id,
                'connector_account_id' => $account->id,
                'connector_schema_source_id' => $source->id,
                'provider_attribute_id' => $providerAttributeId,
            ],
            [
                'last_external_field_key' => $externalKey,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'missing_since' => null,
            ],
        );
    }

    private function membershipForLineage(
        ConnectorAccount $account,
        AdobeProductAttributeSet $set,
        AdobeProductAttributeLineage $lineage,
    ): void {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->firstOrCreate(
            [
                'workspace_id' => $account->workspace_id,
                'connector_account_id' => $account->id,
                'adobe_product_attribute_set_id' => $set->id,
                'adobe_product_attribute_lineage_id' => $lineage->id,
            ],
            [
                'connector_schema_source_id' => $source->id,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'missing_since' => null,
            ],
        );
    }
}
