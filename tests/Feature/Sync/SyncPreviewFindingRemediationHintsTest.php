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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class SyncPreviewFindingRemediationHintsTest extends TestCase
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
    #[DataProvider('requiredAttributesMissingRemediationLocaleProvider')]
    public function adobe_create_required_attributes_missing_includes_variant_edit_hint(
        string $locale,
        string $needle,
    ): void {
        app()->setLocale($locale);

        $finding = [
            'code' => SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing->value,
            'subject' => 'product-1',
            'context' => [],
        ];

        $presentation = app(SyncPreviewFindingPresenter::class)->present(
            $finding,
            $this->presentationContext(),
            'product-1',
        );

        $this->assertStringContainsString($needle, $presentation->summary);
    }

    #[Test]
    #[DataProvider('requiredAttributesMissingWithLabelsRemediationLocaleProvider')]
    public function adobe_create_required_attributes_missing_with_labels_includes_variant_edit_hint(
        string $locale,
        string $needle,
    ): void {
        app()->setLocale($locale);

        $finding = [
            'code' => SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing->value,
            'subject' => 'product-1',
            'context' => [
                'attribute_labels' => 'Колір',
            ],
        ];

        $presentation = app(SyncPreviewFindingPresenter::class)->present(
            $finding,
            $this->presentationContext(),
            'product-1',
        );

        $this->assertStringContainsString($needle, $presentation->summary);
    }

    #[Test]
    #[DataProvider('missingSkuRemediationLocaleProvider')]
    public function missing_sku_includes_variant_sku_edit_hint(string $locale, string $needle): void
    {
        app()->setLocale($locale);

        $finding = [
            'code' => SyncPreviewFindingCode::MissingSku->value,
            'subject' => 'variant-1',
            'context' => [],
        ];

        $presentation = app(SyncPreviewFindingPresenter::class)->present(
            $finding,
            $this->presentationContext(),
            'product-1',
        );

        $this->assertStringContainsString($needle, $presentation->summary);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function requiredAttributesMissingRemediationLocaleProvider(): array
    {
        return [
            'uk' => ['uk', 'варіанти → «Змінити»'],
            'ru' => ['ru', 'варианты → «Изменить»'],
            'en' => ['en', 'Variants → Edit'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function requiredAttributesMissingWithLabelsRemediationLocaleProvider(): array
    {
        return self::requiredAttributesMissingRemediationLocaleProvider();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function missingSkuRemediationLocaleProvider(): array
    {
        return [
            'uk' => ['uk', 'SKU та GTIN варіанта'],
            'ru' => ['ru', 'SKU и GTIN варианта'],
            'en' => ['en', 'Variant SKU and GTIN'],
        ];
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
