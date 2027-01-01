<?php

namespace Tests\Feature\Sync;

use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Enums\SyncDataDomain;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeRemoteCatalog;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\WorkspaceUser;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithEntityTrustFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Sync\EntityTrust\EntityTrustAdobeTransportResponder;
use Tests\TestCase;

class RemoteCatalogImportTableSelectionTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use InteractsWithEntityTrustFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private EntityTrustAdobeTransportResponder $responder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
        $this->responder = new EntityTrustAdobeTransportResponder;
        $this->bindEntityTrustTransport($this->responder);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function table_selection_is_enabled_for_importers_and_renders_record_checkboxes(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $creatable = $this->publishRemoteItem($account, '901', 'SEL-CREATABLE', 'Creatable row', 'simple');

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id]);

        $this->assertTrue($component->instance()->getTable()->isSelectionEnabled());
        $component->assertSeeHtml('fi-ta-record-checkbox');
        $this->assertTrue($component->instance()->isImportSelectableRecord($creatable));
    }

    #[Test]
    public function table_selection_is_disabled_without_manage_products_permission(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createStaffUser(UserRole::Manager);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);
        $this->actingAs($actor);
        $this->publishRemoteItem($account, '902', 'SEL-NO-PERM', 'No perm', 'simple');

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id]);

        $this->assertFalse($component->instance()->getTable()->isSelectionEnabled());
        $component
            ->assertDontSee('fi-ta-record-checkbox')
            ->assertTableBulkActionHidden('importSelectedRemoteProducts');
    }

    #[Test]
    public function linked_remote_rows_are_not_import_selectable(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->publishRemoteItem($account, '903', 'SEL-LINKED', 'Linked row', 'simple');
        [, $variant] = $this->createSimpleEntityTrustProduct($account->workspace, 'SEL-LINKED');
        $linkedItem = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '903')
            ->sole();
        $membership = WorkspaceUser::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('user_id', $actor->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'product_variant_id' => $variant->id,
            'external_identifier' => 'SEL-LINKED',
            'trust_origin' => ExternalRecordLinkTrustOrigin::MerchantConfirmed->value,
            'external_record_discriminator' => '903',
            'established_by_workspace_user_id' => $membership->id,
            'established_at' => now(),
        ]);

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id]);

        $this->assertFalse($component->instance()->isImportSelectableRecord($linkedItem));
    }

    #[Test]
    public function linked_table_row_has_no_record_checkbox_while_creatable_row_has_one(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            2,
        );
        app(RemoteCatalogScanService::class)->append($scan, [
            new RemoteCatalogItemCandidate('921', 'CHK-CREATABLE', 'Creatable checkbox row', 'simple'),
            new RemoteCatalogItemCandidate('922', 'CHK-LINKED', 'Linked checkbox row', 'simple'),
        ]);
        app(RemoteCatalogScanService::class)->publish($scan);
        [, $variant] = $this->createSimpleEntityTrustProduct($account->workspace, 'CHK-LINKED');
        $membership = WorkspaceUser::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('user_id', $actor->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'product_variant_id' => $variant->id,
            'external_identifier' => 'CHK-LINKED',
            'trust_origin' => ExternalRecordLinkTrustOrigin::MerchantConfirmed->value,
            'external_record_discriminator' => '922',
            'established_by_workspace_user_id' => $membership->id,
            'established_at' => now(),
        ]);
        $creatableItem = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '921')
            ->sole();
        $linkedItem = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '922')
            ->sole();

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id]);
        $this->assertTrue($component->instance()->isImportSelectableRecord($creatableItem));
        $this->assertFalse($component->instance()->isImportSelectableRecord($linkedItem));

        $component
            ->assertSee('Creatable checkbox row')
            ->assertSee('Linked checkbox row');

        $html = $component->html();
        preg_match_all('/<tbody\b[^>]*>.*?<\/tbody>/is', $html, $tbodyMatches);
        $this->assertNotEmpty($tbodyMatches[0], 'Expected table tbody in rendered HTML.');
        $tbody = $tbodyMatches[0][0];
        preg_match_all('/<input\b[^>]*\bfi-ta-record-checkbox\b[^>]*>/i', $tbody, $checkboxMatches);

        // Filament 5.7.6 omits the record checkbox entirely when checkIfRecordIsSelectableUsing is false
        // (@if ($recordIsSelectable) in tables index.blade.php), rather than rendering it disabled.
        $this->assertCount(1, $checkboxMatches[0], 'Only the creatable row should have a record checkbox.');
        $this->assertStringNotContainsString(
            'fi-ta-record-checkbox',
            $this->tableRowHtmlContaining($tbody, 'CHK-LINKED'),
        );
        $this->assertStringContainsString(
            'fi-ta-record-checkbox',
            $this->tableRowHtmlContaining($tbody, 'CHK-CREATABLE'),
        );
    }

    #[Test]
    public function import_selected_bulk_action_is_promoted_primary_toolbar_button(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->publishRemoteItem($account, '910', 'SEL-PROMOTED', 'Promoted bulk', 'simple');

        $table = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->instance()
            ->getTable();

        $importAction = $table->getBulkAction('importSelectedRemoteProducts');
        $this->assertInstanceOf(BulkAction::class, $importAction);
        $this->assertSame('primary', $importAction->getColor());

        $hasTopLevelImport = false;
        foreach ($table->getToolbarActions() as $toolbarAction) {
            if ($toolbarAction instanceof BulkAction && $toolbarAction->getName() === 'importSelectedRemoteProducts') {
                $hasTopLevelImport = true;
            }

            if ($toolbarAction instanceof BulkActionGroup) {
                $this->assertArrayNotHasKey(
                    'importSelectedRemoteProducts',
                    $toolbarAction->getFlatActions(),
                    'Primary import must not be nested inside BulkActionGroup.',
                );
            }
        }

        $this->assertTrue($hasTopLevelImport);
    }

    #[Test]
    public function bulk_import_action_opens_dialog_for_two_selected_creatable_rows(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            2,
        );
        app(RemoteCatalogScanService::class)->append($scan, [
            new RemoteCatalogItemCandidate('911', 'SEL-A', 'Row A', 'simple'),
            new RemoteCatalogItemCandidate('912', 'SEL-B', 'Row B', 'simple'),
        ]);
        app(RemoteCatalogScanService::class)->publish($scan);
        $first = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '911')
            ->sole();
        $second = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '912')
            ->sole();

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->callTableBulkAction('importSelectedRemoteProducts', [$first, $second])
            ->assertSet('remoteCatalogImportWizard', 'dialog')
            ->assertSet('remoteCatalogImportSelection', [(string) $first->id, (string) $second->id]);
    }

    #[Test]
    public function bulk_import_action_caps_selection_at_fifty_rows_and_notifies(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);

        $candidates = [];
        for ($i = 1; $i <= 51; $i++) {
            $candidates[] = new RemoteCatalogItemCandidate((string) (9000 + $i), 'BULK-'.$i, 'Bulk '.$i, 'simple');
        }

        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            count($candidates),
        );
        app(RemoteCatalogScanService::class)->append($scan, $candidates);
        app(RemoteCatalogScanService::class)->publish($scan);

        $records = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->orderBy('id')
            ->get();

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->callTableBulkAction('importSelectedRemoteProducts', $records->all())
            ->assertSet('remoteCatalogImportWizard', 'dialog');

        $this->assertCount(RemoteCatalogImportRunService::MAX_ITEMS_PER_RUN, $component->get('remoteCatalogImportSelection'));
    }

    private function tableRowHtmlContaining(string $tbodyHtml, string $needle): string
    {
        preg_match_all('/<tr\b[^>]*>.*?<\/tr>/is', $tbodyHtml, $rowMatches);
        foreach ($rowMatches[0] as $rowHtml) {
            if (str_contains($rowHtml, $needle)) {
                return $rowHtml;
            }
        }

        $this->fail('Could not find table row containing '.$needle);
    }

    private function publishRemoteItem(ConnectorAccount $account, string $remoteIdentifier, string $sku, string $name, string $type): RemoteCatalogSnapshotItem
    {
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            1,
        );
        app(RemoteCatalogScanService::class)->append($scan, [new RemoteCatalogItemCandidate($remoteIdentifier, $sku, $name, $type)]);
        app(RemoteCatalogScanService::class)->publish($scan);

        return RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', $remoteIdentifier)
            ->sole();
    }
}
