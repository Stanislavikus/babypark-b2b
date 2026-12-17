<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Sync\Preview\Presentation\SyncPreviewFindingPresenter;
use App\Support\Sync\Preview\Presentation\SyncPreviewPresentationContext;
use App\Support\Sync\SyncExternalContext;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class SyncPreviewStrollerColorFindingPresentationTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobePaaSSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
    }

    #[Test]
    public function stroller_set_message_mentions_set_name_and_color_without_default_wording(): void
    {
        app()->setLocale('uk');

        $finding = [
            'code' => SyncPreviewFindingCode::DefaultSetRequiresStrollerColor->value,
            'subject' => 'product-1',
            'context' => [
                'attribute_set_name' => 'Дитячі коляски',
                'attribute_set_id' => 9,
            ],
        ];

        $presentation = app(SyncPreviewFindingPresenter::class)->present(
            $finding,
            $this->presentationContext(),
            'product-1',
        );

        $this->assertStringContainsString('Дитячі коляски', $presentation->summary);
        $this->assertStringContainsString('колір', mb_strtolower($presentation->summary));
        $this->assertStringNotContainsString('Default', $presentation->summary);
        $this->assertStringNotContainsString('Змініть набір', $presentation->summary);
    }

    #[Test]
    public function default_set_message_keeps_change_set_guidance(): void
    {
        app()->setLocale('uk');

        $finding = [
            'code' => SyncPreviewFindingCode::DefaultSetRequiresStrollerColor->value,
            'subject' => 'product-1',
            'context' => [
                'attribute_set_name' => 'Default',
                'attribute_set_id' => 4,
            ],
        ];

        $presentation = app(SyncPreviewFindingPresenter::class)->present(
            $finding,
            $this->presentationContext(),
            'product-1',
        );

        $this->assertStringContainsString('Default', $presentation->summary);
        $this->assertStringContainsString('Змініть набір', $presentation->summary);
    }

    private function presentationContext(): SyncPreviewPresentationContext
    {
        $account = $this->createConnectorAccount($this->workspace);
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));

        return new SyncPreviewPresentationContext(
            actor: $this->actor,
            workspace: $this->workspace,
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
    }
}
