<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Support\Sync\Preview\Presentation\SyncPreviewFindingPresenter;
use App\Support\Sync\Preview\Presentation\SyncPreviewPresentationContext;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\TestCase;

class SyncPreviewEffectiveMappingConflictAttentionTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);
    }

    #[Test]
    public function conflict_finding_remediation_links_to_attributes_tab_with_search(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount();
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'preview-conflict',
        ]);
        $user = User::factory()->create();

        $context = new SyncPreviewPresentationContext(
            actor: $user,
            workspace: $workspace,
            accountId: $account->id,
            configuration: $configuration,
            configurationSnapshot: [],
            bindingsById: [],
            historicalMappingsByBindingId: [],
            currentMappingsByBindingId: [],
            variantsById: [],
            canManageSetup: true,
            canViewMappings: true,
            canManageMappings: true,
            historicalAttributeSetId: null,
            currentAttributeSetId: null,
        );

        $finding = [
            'code' => 'effective_mapping_external_key_conflict',
            'subject' => 'shared_color',
            'context' => [
                'external_field_key' => 'shared_color',
            ],
        ];

        $presentation = app(SyncPreviewFindingPresenter::class)->present($finding, $context, 'product-id');
        $this->assertNotEmpty($presentation->destinations);

        $destination = $presentation->destinations[0];
        $expected = ManageSyncFieldMappings::getUrl([
            'account' => $account->id,
            'configuration' => $configuration->id,
            'search' => 'shared_color',
        ]);

        $this->assertSame(__('sync_preview.actions.configure_mapping'), $destination->actionLabel);
        $this->assertSame($expected, $destination->actionUrl);
    }
}
