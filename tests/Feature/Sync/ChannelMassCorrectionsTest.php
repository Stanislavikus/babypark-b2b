<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductChannelProblemKind;
use App\Enums\ProductChannelProposalLevel;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Jobs\Connectors\SyncPreviewRunJob;
use App\Models\AdobeProductAttributeSetOverride;
use App\Models\AdobeProductCategory;
use App\Models\AdobeProductCategoryOverride;
use App\Models\ChannelCorrection;
use App\Models\ChannelCorrectionChange;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\AdobeProductClassificationMutationService;
use App\Services\Sync\ProductChannelProblemReadService;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPreviewCapability;
use App\Support\Sync\ProductChannel\ProductChannelProblemIndex;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsChannelProblemScenarios;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Sync\CountingSyncPreviewCapability;
use Tests\TestCase;

final class ChannelMassCorrectionsTest extends TestCase
{
    use BuildsChannelProblemScenarios;
    use ConfiguresSyncSupportProfiles;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    private ConnectorAccount $account;

    private SyncConfiguration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
            [SyncDataDomain::Products, SyncSemanticOperation::Export, SyncRunMode::Live],
        ]);
        $this->app->instance(AdobeProductExportPreviewCapability::class, new CountingSyncPreviewCapability);
        Queue::fake([SyncPreviewRunJob::class]);
        app()->setLocale('uk');

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        [$this->account, $this->configuration] = $this->toolShopChannel($this->workspace);
    }

    #[Test]
    public function the_platform_decides_the_level_by_itself(): void
    {
        $products = $this->products(60);
        $products[0]->update(['name' => 'Компресор 500 Вт']); // in the category "Дрилі"
        $products[11]->update(['merchant_type' => 'Чохол']);
        // The name of the platform's category only resembles the one of the store.
        $this->toolCategories['Рулетки']->update(['name' => 'Рулетка']);
        Product::withoutWorkspaceScope()->where('category_id', $this->toolCategories['Перфоратори']->id)
            ->whereKeyNot($products[11]->id)->update(['merchant_type' => 'Інструмент']);
        $index = $this->index();
        $level = fn (int $number): ProductChannelProposalLevel => $index->proposals[$products[$number]->id][ProductChannelProblemKind::Category->value]->level;

        $this->assertSame(ProductChannelProposalLevel::Exact, $level(1));
        $this->assertSame(ProductChannelProposalLevel::Confirm, $level(8));
        $this->assertSame(ProductChannelProposalLevel::Individual, $level(0));
        $this->assertStringContainsString('згадано іншу категорію магазину: «Компресори»', $index->proposals[$products[0]->id]['category']->reason);
        $this->assertSame(ProductChannelProposalLevel::Individual, $level(11));
        // Four products of the store are too few to call their set a rule.
        $this->assertSame(ProductChannelProposalLevel::Confirm, $index->proposals[$products[1]->id]['attribute_set']->level);
        $this->assertSame(ProductChannelProposalLevel::Individual, $index->proposals[$products[0]->id]['attribute_set']->level);
        $this->assertEqualsCanonicalizing([$products[0]->id, $products[11]->id], $index->productIdsOfLevel(ProductChannelProposalLevel::Individual));
    }

    #[Test]
    public function a_page_and_the_whole_channel_give_a_product_the_same_level(): void
    {
        $products = $this->products(60);
        Product::withoutWorkspaceScope()->where('category_id', $this->toolCategories['Дрилі']->id)->update(['name' => 'Насадка для компресора']);
        $whole = $this->index()->proposals[$products[0]->id]['category'];

        $this->assertEquals($whole, $this->index([$products[0]->id])->proposals[$products[0]->id]['category']);
        // All products of the category are named so: a reason for one confirmation, not for six questions.
        $this->assertSame(ProductChannelProposalLevel::Confirm, $whole->level);
    }

    #[Test]
    public function one_button_corrects_only_what_is_certain_and_is_gone_afterwards(): void
    {
        $products = $this->products(30);
        $products[0]->update(['name' => 'Компресор 500 Вт']);

        $this->page()
            ->assertSet('correctionLevels', ['exact' => 29, 'confirm' => 29, 'individual' => 1])
            ->assertActionHasLabel('fixExact', 'Виправити однозначні: 29')
            ->callAction('fixExact')
            ->assertNotified('Виправлено 29 проблем у 29 товарах')
            ->assertSet('correctionLevels.exact', 0)
            ->assertActionHidden('fixExact')
            ->assertSee('Виправлено 29 проблем у 29 товарах');

        $this->assertSame(29, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());
        $this->assertFalse(AdobeProductCategoryOverride::withoutWorkspaceScope()->where('product_id', $products[0]->id)->exists());
        $this->assertSame(0, AdobeProductAttributeSetOverride::withoutWorkspaceScope()->count());
        $this->assertSame(0, ConnectorCategoryMapping::withoutWorkspaceScope()->count());
        // The corrected products are checked by themselves.
        Queue::assertPushed(SyncPreviewRunJob::class, 1);
        $this->assertTrue(SyncRun::withoutWorkspaceScope()->latest('created_at')->latest('id')->first()->only_changed);
    }

    #[Test]
    public function a_group_is_confirmed_without_the_rows_a_person_left_out(): void
    {
        $products = $this->products(30);
        $drills = [$products[0], $products[10], $products[20]];
        $decisions = $this->index()->decisionsOfLevel(ProductChannelProposalLevel::Confirm);
        $drill = array_key_first(array_filter($decisions, fn (array $decision): bool => str_contains($decision['proposal']->reason, 'Дрилі')));
        $this->assertCount(10, $decisions);

        $this->page()
            ->call('setProblemFilter', 'level:confirm')
            ->assertSee('Набір атрибутів: Інструмент')
            ->set('problemDetail', $drill)
            ->assertCanSeeTableRecords($drills)
            ->assertCanNotSeeTableRecords([$products[1]])
            ->callTableBulkAction('acceptProposalsBulk', [$products[0], $products[10]]);

        $this->assertEqualsCanonicalizing(
            [$products[0]->id, $products[10]->id],
            AdobeProductAttributeSetOverride::withoutWorkspaceScope()->pluck('product_id')->all(),
        );
        // The exact category of the same product is another level and stays untouched.
        $this->assertSame(0, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function a_mass_confirmation_never_takes_a_contradicting_proposal_but_a_person_can(): void
    {
        $products = $this->products(10);
        $products[0]->update(['name' => 'Компресор 500 Вт']);

        $page = $this->page()
            ->callTableBulkAction('acceptProposalsBulk', $products);
        $this->assertSame(9, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());

        $page->call('acceptProductProposal', $products[0]->id, 'category');
        $this->assertSame(10, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function a_rejected_value_is_not_proposed_again_until_the_rejection_is_undone(): void
    {
        $products = $this->products(10);

        $page = $this->page()
            ->call('setProblemFilter', 'category:missing')
            ->callTableBulkAction('rejectProposalsBulk', [$products[0]]);

        $this->assertArrayNotHasKey($products[0]->id, $this->index()->proposals);
        $this->assertCount(9, $this->index()->proposals);
        $this->assertContains($products[0]->id, $this->index()->productIdsOfLevel(ProductChannelProposalLevel::Individual));

        $page->call('undoCorrection', ChannelCorrection::withoutWorkspaceScope()->value('id'));
        $this->assertCount(10, $this->index()->proposals);
    }

    #[Test]
    public function undo_works_for_a_field_a_product_a_selection_and_everything(): void
    {
        $products = $this->products(10);
        $page = $this->page()->callTableBulkAction('acceptProposalsBulk', $products);
        $correction = ChannelCorrection::withoutWorkspaceScope()->sole();
        $this->assertSame([10, 20], [$correction->products_count, $correction->problems_count]);
        $change = fn (int $number, string $field): string => ChannelCorrectionChange::withoutWorkspaceScope()
            ->where('product_id', $products[$number]->id)->where('field', $field)->value('id');

        $page->mountAction('correctionHistory', ['correction' => $correction->id])
            ->assertMountedActionModalSee('TOOL-0000')
            ->assertMountedActionModalSee('Інструменти > Дрилі')
            ->call('undoCorrectionChange', $change(0, 'category'));
        $this->assertDecisions(categories: 9, sets: 10);

        $page->call('undoCorrectionOfProduct', $products[1]->id);
        $this->assertDecisions(categories: 8, sets: 9);

        $page->set('chosenCorrectionChanges', [$change(2, 'category'), $change(3, 'attribute_set')])->call('undoChosenCorrectionChanges');
        $this->assertDecisions(categories: 7, sets: 8);
        $this->assertNull($correction->refresh()->undone_at);

        $page->call('undoCorrection', $correction->id)->assertSet('lastCorrection', null);
        $this->assertDecisions(categories: 0, sets: 0);
        $this->assertNotNull($correction->refresh()->undone_at);
    }

    #[Test]
    public function an_undo_keeps_what_a_person_changed_later(): void
    {
        $products = $this->products(10);
        $page = $this->page()->callAction('fixExact');
        app(AdobeProductClassificationMutationService::class)
            ->replaceProductCategoryOverrides($this->actor, $this->workspace, $this->account, $products[0], ['105']);

        $page->call('undoCorrection', ChannelCorrection::withoutWorkspaceScope()->value('id'))
            ->assertNotified('Повернуто 9 значень');

        $this->assertSame(['105'], AdobeProductCategoryOverride::withoutWorkspaceScope()->pluck('external_category_id')->all());
        $this->assertNull(ChannelCorrection::withoutWorkspaceScope()->value('undone_at'));
    }

    #[Test]
    public function an_undo_brings_back_the_previous_value_and_the_previous_rule(): void
    {
        $this->mapToolCategories($this->account);
        ConnectorCategoryMapping::withoutWorkspaceScope()->update(['adobe_product_attribute_set_id' => null]);
        $products = $this->products(10);
        $page = $this->page()
            ->call('setProblemFilter', 'set:missing')
            ->callAction('acceptShownProposals', ['as_rule' => true]);
        $this->assertSame(10, ConnectorCategoryMapping::withoutWorkspaceScope()->whereNotNull('adobe_product_attribute_set_id')->count());

        $page->call('undoCorrection', ChannelCorrection::withoutWorkspaceScope()->value('id'));
        $this->assertSame(10, ConnectorCategoryMapping::withoutWorkspaceScope()->whereNull('adobe_product_attribute_set_id')->count());

        $this->travel(1)->minutes();
        $assign = fn (string $category) => $page->callTableBulkAction('assignMagentoCategoryBulk', [$products[0]], ['external_category_ids' => [$category]]);
        $assign('103');
        $this->travel(1)->minutes();
        $assign('104');
        $page->call('undoCorrection', ChannelCorrection::withoutWorkspaceScope()->latest('created_at')->value('id'));
        $this->assertSame(['103'], AdobeProductCategoryOverride::withoutWorkspaceScope()->pluck('external_category_id')->all());
    }

    #[Test]
    public function products_that_became_worse_after_the_check_are_named(): void
    {
        $products = $this->products(10);
        $page = $this->page()->callAction('fixExact')->assertSet('lastCorrection.checked', false);

        SyncRun::withoutWorkspaceScope()->where('only_changed', true)->delete();
        $this->travel(1)->minutes();
        $run = $this->toolCheck($this->workspace, $this->actor, $this->configuration, $products, array_fill(0, 10, []));
        SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->update(['outcome' => SyncPreviewOutcome::Ready->value, 'findings' => '[]']);
        SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->where('product_id', $products[4]->id)->update([
            'outcome' => SyncPreviewOutcome::Blocked->value,
            'findings' => json_encode([['code' => SyncPreviewFindingCode::MappedFieldAbsentFromSelectedSet->value, 'subject' => 'power']]),
        ]);

        $page->call('refreshChannelStateFromPoll')
            ->assertSet('lastCorrection.ready', 9)
            ->assertSet('lastCorrection.worse', 1)
            ->mountAction('correctionHistory', ['correction' => $page->get('lastCorrection')['id']])
            ->call('openCorrection', $page->get('lastCorrection')['id'], true)
            ->assertMountedActionModalSee('TOOL-0004')
            ->assertMountedActionModalDontSee('TOOL-0005');
    }

    #[Test]
    public function a_set_alone_is_doubted_like_a_category_unless_a_person_chose_the_category(): void
    {
        $this->mapToolCategories($this->account);
        ConnectorCategoryMapping::withoutWorkspaceScope()->update(['adobe_product_attribute_set_id' => null]);
        $products = $this->products(10);
        $products[0]->update(['name' => 'Компресор 500 Вт']);
        $level = fn (int $number): ProductChannelProposalLevel => $this->index()->proposals[$products[$number]->id]['attribute_set']->level;

        $this->assertSame(ProductChannelProposalLevel::Individual, $level(0));
        $this->assertSame(ProductChannelProposalLevel::Confirm, $level(1));

        app(AdobeProductClassificationMutationService::class)
            ->replaceProductCategoryOverrides($this->actor, $this->workspace, $this->account, $products[0], ['100']);
        $this->assertSame(ProductChannelProposalLevel::Confirm, $level(0));
    }

    #[Test]
    public function a_rule_names_the_products_it_made_worse_too(): void
    {
        $products = $this->products(20);
        // One of two drills is chosen, the rule concerns both.
        $page = $this->page()->searchTable('Дрилі 0000')
            ->call('setProblemFilter', 'category:missing')
            ->callAction('acceptShownProposals', ['as_rule' => true]);

        SyncRun::withoutWorkspaceScope()->where('only_changed', true)->delete();
        $this->travel(1)->minutes();
        $run = $this->toolCheck($this->workspace, $this->actor, $this->configuration, $products, array_fill(0, 20, []));
        SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->where('product_id', $products[10]->id)->update([
            'findings' => json_encode([['code' => SyncPreviewFindingCode::MappedFieldAbsentFromSelectedSet->value, 'subject' => 'power']]),
        ]);

        $page->call('refreshChannelStateFromPoll')
            ->assertSet('lastCorrection.worse', 1)
            ->mountAction('correctionHistory', ['correction' => $page->get('lastCorrection')['id']])
            ->call('openCorrection', $page->get('lastCorrection')['id'], true)
            ->assertMountedActionModalSee('Стало гірше: 1: TOOL-0010');
    }

    #[Test]
    public function nothing_can_be_corrected_or_undone_without_the_permission_or_from_another_shop(): void
    {
        $this->products(10);
        $this->page()->callAction('fixExact');
        $correction = ChannelCorrection::withoutWorkspaceScope()->value('id');
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        $this->page()
            ->assertActionHidden('fixExact')
            ->call('undoCorrection', $correction)
            ->assertNotified(__('product_channels.workbench.bulk.unauthorized'));
        $this->assertSame(10, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function a_category_that_left_the_store_cannot_come_back_by_an_undo(): void
    {
        $products = $this->products(1);
        $page = $this->page()->callTableBulkAction('assignMagentoCategoryBulk', [$products[0]], ['external_category_ids' => ['103']]);
        $this->travel(1)->minutes();
        $page->callTableBulkAction('assignMagentoCategoryBulk', [$products[0]], ['external_category_ids' => ['104']]);
        AdobeProductCategory::withoutWorkspaceScope()->where('external_category_id', '103')->update(['missing_since' => now(), 'is_active' => false]);

        $page->call('undoCorrection', ChannelCorrection::withoutWorkspaceScope()->latest('created_at')->value('id'));
        $this->assertSame(['104'], AdobeProductCategoryOverride::withoutWorkspaceScope()->pluck('external_category_id')->all());
    }

    private function assertDecisions(int $categories, int $sets): void
    {
        $this->assertSame([$categories, $sets], [
            AdobeProductCategoryOverride::withoutWorkspaceScope()->count(),
            AdobeProductAttributeSetOverride::withoutWorkspaceScope()->count(),
        ]);
    }

    /** @return list<Product> without a category and a set of the store */
    private function products(int $count): array
    {
        $products = $this->toolProducts($this->workspace, $this->actor, $this->configuration, $count, fn (): array => []);
        $this->travel(1)->minutes();

        return $products;
    }

    /** @param  ?list<int>  $productIds */
    private function index(?array $productIds = null): ProductChannelProblemIndex
    {
        return app(ProductChannelProblemReadService::class)->index(
            $this->actor,
            $this->workspace,
            $this->account->fresh(),
            $this->configuration->id,
            SyncRun::withoutWorkspaceScope()->where('status', 'completed')->latest('completed_at')->value('id'),
            $productIds,
        );
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->actor)->test(ManageAdobeProductsChannel::class, ['account' => $this->account->id]);
    }
}
