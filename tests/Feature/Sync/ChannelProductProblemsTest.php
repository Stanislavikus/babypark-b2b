<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductChannelProblemKind;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Models\AdobeProductAttributeSetOverride;
use App\Models\AdobeProductCategory;
use App\Models\AdobeProductCategoryOverride;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\ProductChannelProblemReadService;
use App\Services\Sync\ProductChannelSelectionService;
use App\Support\Sync\ProductChannel\ProductChannelProblemIndex;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsChannelProblemScenarios;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class ChannelProductProblemsTest extends TestCase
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
    public function the_list_and_a_chosen_problem_read_the_same_five_hundred_problems(): void
    {
        $products = $this->products(100, fn (): array => ['photo', 'description', 'power']);
        $index = $this->index();

        $this->assertCount(5, $index->groups);
        $this->assertSame(500, array_sum(array_map(fn ($group): int => count($group->productIds), $index->groups)));
        $this->assertSame(500, array_sum(array_map('count', $index->keysByProductId)));
        $this->assertCount(5, $index->groupsForProduct((int) $products[0]->id));
        $this->assertSame([100], array_values(array_unique(array_map(fn ($group): int => count($group->productIds), $index->groups))));

        $this->page()
            ->assertSet('productsWithProposals', 100)
            ->assertCount('problemGroups', 5)
            ->assertDontSee('Чому і звідки')
            ->call('setProblemFilter', 'category:missing')
            ->assertSee('Чому і звідки')
            ->assertSee('Не заповнені атрибути')
            ->assertSee('Інструменти &gt; Дрилі', false)
            ->assertSee('Система підібрала значення для 100 із 100 товарів')
            ->assertActionHasLabel('acceptShownProposals', 'Порівняти й прийняти для 100 товарів')
            ->searchTable('Дрилі')
            ->assertActionHasLabel('acceptShownProposals', 'Порівняти й прийняти для 10 товарів')
            ->searchTable('')
            ->call('setProblemFilter', 'data:photo')
            ->assertSee('Готового значення немає');
    }

    #[Test]
    public function a_problem_above_the_table_only_filters_it(): void
    {
        $this->mapToolCategories($this->account);
        $products = $this->products(6, fn (int $number): array => $number < 2 ? ['photo'] : []);

        $this->page()
            ->call('setProblemFilter', 'data:photo')
            ->assertCanSeeTableRecords(array_slice($products, 0, 2))
            ->assertCanNotSeeTableRecords(array_slice($products, 2))
            ->call('setProblemFilter', 'data:photo')
            ->assertCanSeeTableRecords($products);
    }

    #[Test]
    public function hundreds_of_empty_attributes_stay_one_problem_and_the_table_names_them(): void
    {
        $this->mapToolCategories($this->account);
        $products = $this->products(30, fn (): array => []);
        $fields = fn (int $number): array => array_map(fn (int $field): string => 'Поле '.($number * 20 + $field), range(1, 20));

        foreach ($products as $number => $product) {
            SyncRunItem::withoutWorkspaceScope()->where('product_id', $product->id)->update([
                'outcome' => SyncPreviewOutcome::Blocked->value,
                'findings' => json_encode([[
                    'code' => SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing->value,
                    'subject' => $product->sku,
                    'context' => ['attribute_codes' => 'x', 'attribute_labels' => implode(', ', ['Потужність', ...$fields($number)])],
                ]]),
            ]);
        }

        $index = $this->index();
        $this->assertSame(['characteristic:blocking'], array_keys($index->groups));
        $this->assertCount(601, $index->groups['characteristic:blocking']->details);
        $this->assertSame('Потужність', $index->groups['characteristic:blocking']->details[0]->label);

        $this->page()
            ->assertCount('problemGroups', 1)
            ->call('setProblemFilter', 'characteristic:blocking')
            ->assertCanSeeTableRecords(array_slice($products, 0, 20))
            ->assertTableColumnVisible('problem_details')
            ->assertTableColumnHidden('problem_proposed')
            ->set('problemDetail', 'Поле 41')
            ->assertCanSeeTableRecords([$products[2]])
            ->assertCanNotSeeTableRecords([$products[0], $products[1], $products[3]])
            ->call('setProblemFilter', null)
            ->assertSet('problemDetail', null);
    }

    #[Test]
    public function the_column_of_problems_sorts_by_what_stops_the_transfer(): void
    {
        $this->mapToolCategories($this->account);
        $problems = [[], ['photo', 'description'], ['power'], ['photo'], ['power', 'photo']];
        $products = $this->products(5, fn (int $number): array => $problems[$number]);
        $worstFirst = [$products[4], $products[2], $products[1], $products[3], $products[0]];

        $this->page()
            ->sortTable('problems')
            ->assertCanSeeTableRecords($worstFirst, inOrder: true)
            ->sortTable('problems', 'desc')
            ->assertCanSeeTableRecords(array_reverse($worstFirst), inOrder: true);
    }

    #[Test]
    public function one_confirmation_sets_the_category_of_a_hundred_products_and_nothing_else(): void
    {
        $products = $this->products(100, fn (): array => ['photo']);

        $page = $this->page()
            ->call('setProblemFilter', 'category:missing')
            ->mountAction('acceptShownProposals')
            ->assertMountedActionModalSee('Назва збігається з категорією товару «Дрилі» на 100%')
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('awaitingCheckCount', 100);

        $this->assertSame(100, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());
        $this->assertSame('100', AdobeProductCategoryOverride::withoutWorkspaceScope()->where('product_id', $products[0]->id)->value('external_category_id'));
        // Without the explicit choice there is no rule, and the other problem stays a separate decision.
        $this->assertSame(0, ConnectorCategoryMapping::withoutWorkspaceScope()->count());
        $this->assertSame(0, AdobeProductAttributeSetOverride::withoutWorkspaceScope()->count());

        $page->assertSet('problemFilter', null)
            ->call('setProblemFilter', 'set:missing')
            ->callAction('acceptShownProposals')
            ->assertSet('productsWithProposals', 0);

        $this->assertSame(100, AdobeProductAttributeSetOverride::withoutWorkspaceScope()->count());
        $this->assertSame(['data:photo'], array_keys($this->index()->groups));
    }

    #[Test]
    public function the_rule_answers_for_new_products_of_the_same_category(): void
    {
        $this->products(20, fn (): array => []);

        $this->page()
            ->call('setProblemFilter', 'category:missing')
            ->mountAction('acceptShownProposals')
            ->assertMountedActionModalSeeHtml('Категорія «Дрилі» → Інструменти &gt; Дрилі. Товарів цієї категорії в каналі: 2.')
            ->setActionData(['as_rule' => true])
            ->callMountedAction();

        $this->assertSame(10, ConnectorCategoryMapping::withoutWorkspaceScope()->count());
        $this->assertSame(0, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());

        $new = $this->newProduct('Дрилі');
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $this->configuration->id, [$new->id]);

        $this->assertNotContains('category:missing', $this->index()->keysByProductId[$new->id]);
    }

    #[Test]
    public function a_rule_for_the_set_keeps_the_category_of_the_mapping(): void
    {
        $this->mapToolCategories($this->account);
        ConnectorCategoryMapping::withoutWorkspaceScope()->update(['adobe_product_attribute_set_id' => null]);
        $this->products(10, fn (): array => []);

        $this->page()
            ->call('setProblemFilter', 'set:missing')
            ->callAction('acceptShownProposals', ['as_rule' => true]);

        $this->assertSame(10, ConnectorCategoryMapping::withoutWorkspaceScope()->where('adobe_product_attribute_set_id', $this->toolSet->id)->count());
        $this->assertSame('100', ConnectorCategoryMapping::withoutWorkspaceScope()->where('category_id', $this->toolCategories['Дрилі']->id)->value('external_category_id'));
        $this->assertSame([], $this->index()->groups);
    }

    #[Test]
    public function a_category_chosen_for_one_product_never_becomes_a_rule_about_the_set(): void
    {
        $this->mapToolCategories($this->account);
        ConnectorCategoryMapping::withoutWorkspaceScope()->update(['adobe_product_attribute_set_id' => null]);
        [$product] = $this->products(1, fn (): array => []);
        AdobeProductCategoryOverride::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $this->account->id,
            'product_id' => $product->id,
            'external_category_id' => '105',
        ]);

        $this->assertNull($this->index()->proposals[$product->id][ProductChannelProblemKind::AttributeSet->value]->masterCategoryId);
    }

    #[Test]
    public function only_the_chosen_products_change(): void
    {
        $products = $this->products(10, fn (): array => []);

        $this->page()->callTableBulkAction('acceptProposalsBulk', array_slice($products, 0, 3));

        $this->assertEqualsCanonicalizing(
            array_column(array_slice($products, 0, 3), 'id'),
            AdobeProductCategoryOverride::withoutWorkspaceScope()->pluck('product_id')->all(),
        );
        // By product both values of the product are confirmed at once.
        $this->assertSame(3, AdobeProductAttributeSetOverride::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function one_value_of_one_product_is_confirmed_in_its_panel(): void
    {
        [$product, $other] = $this->products(2, fn (): array => ['power']);

        $this->page()
            ->assertTableColumnStateSet('data_state', '69%', $product)
            ->callTableColumnAction('problems', $product)
            ->assertMountedActionModalSee('Не вибрано категорію магазину')
            ->assertMountedActionModalSee('Не заповнені атрибути')
            ->assertMountedActionModalSee('Потужність')
            ->assertMountedActionModalSee('Такий набір мають 4 із 4 товарів магазину')
            ->assertMountedActionModalSeeHtml('wire:click="acceptProductProposal('.$product->id.', \'category\')"')
            ->call('acceptProductProposal', $product->id, 'category');

        $this->assertSame([$product->id], AdobeProductCategoryOverride::withoutWorkspaceScope()->pluck('product_id')->all());
        $this->assertSame(0, AdobeProductAttributeSetOverride::withoutWorkspaceScope()->count());
        $this->assertCount(3, $this->index()->groupsForProduct($other->id));
    }

    #[Test]
    public function what_changed_during_the_comparison_is_not_written(): void
    {
        $this->products(10, fn (): array => []);
        $page = $this->page()->call('setProblemFilter', 'category:missing')->mountAction('acceptShownProposals');

        AdobeProductCategory::withoutWorkspaceScope()->where('external_category_id', '100')->update(['is_active' => false]);

        $page->callMountedAction()
            ->assertNotified(__('product_channels.workbench.problems.changed_meanwhile'));
        $this->assertSame(0, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function a_product_moved_to_another_category_during_the_comparison_needs_a_new_confirmation(): void
    {
        [$product] = $this->products(1, fn (): array => []);
        $before = $this->index()->proposals[$product->id][ProductChannelProblemKind::Category->value];
        $page = $this->page()->call('setProblemFilter', 'category:missing')->mountAction('acceptShownProposals');

        $twin = $this->toolCategories['Дрилі']->replicate();
        $twin->save();
        $product->update(['category_id' => $twin->id]);
        $this->assertSame($before->proposedValue, $this->index()->proposals[$product->id][ProductChannelProblemKind::Category->value]->proposedValue);

        $page->callMountedAction(['as_rule' => true])
            ->assertNotified(__('product_channels.workbench.problems.changed_meanwhile'));
        $this->assertSame(0, ConnectorCategoryMapping::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function categories_stay_unavailable_when_the_store_has_none_left(): void
    {
        $this->mapToolCategories($this->account);
        $this->products(1, fn (): array => []);
        AdobeProductCategory::withoutWorkspaceScope()->update(['missing_since' => now(), 'is_active' => false]);

        $this->assertSame(['category:unavailable'], array_keys($this->index()->groups));
    }

    #[Test]
    public function a_category_that_left_the_store_is_a_problem_with_the_value_now(): void
    {
        $this->mapToolCategories($this->account);
        AdobeProductCategory::withoutWorkspaceScope()->where('external_category_id', '100')->update(['missing_since' => now(), 'is_active' => false]);
        $this->storeCategory($this->account, '900', 'Дрилі', 'Новий розділ');
        [$product] = $this->products(1, fn (): array => []);

        $proposal = $this->index()->proposals[$product->id][ProductChannelProblemKind::Category->value];

        $this->assertSame(['category:unavailable'], array_keys($this->index()->groups));
        $this->assertSame('Інструменти > Дрилі', $proposal->currentLabel);
        $this->assertSame('Новий розділ > Дрилі', $proposal->proposedLabel);
    }

    #[Test]
    public function two_equal_categories_of_the_store_give_no_proposal_unless_the_parent_decides(): void
    {
        $this->storeCategory($this->account, '900', 'Дрилі', 'Інший розділ');
        $this->storeCategory($this->account, '901', 'Перфоратори');
        [$drill, $hammer] = $this->products(2, fn (): array => []);
        $proposals = $this->index()->proposals;

        $this->assertSame('100', $proposals[$drill->id][ProductChannelProblemKind::Category->value]->proposedValue);
        $this->assertArrayNotHasKey($hammer->id, $proposals);
    }

    #[Test]
    public function without_the_permission_nothing_can_be_confirmed(): void
    {
        [$product] = $this->products(1, fn (): array => []);
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        $this->page()
            ->call('setProblemFilter', 'category:missing')
            ->assertActionHidden('acceptShownProposals')
            ->call('acceptProductProposal', $product->id, 'category')
            ->assertNotified(__('product_channels.workbench.bulk.unauthorized'));

        $this->assertSame(0, AdobeProductCategoryOverride::withoutWorkspaceScope()->count());
    }

    /** @return array<string, array{0: int, 1: int, 2: int, 3: callable(int): list<string>}> */
    public static function sizes(): array
    {
        return [
            '100 products, 5 problems' => [100, 5, 0, fn (int $number): array => $number < 5 ? ['photo'] : []],
            '100 products, 150 problems' => [100, 150, 5, fn (int $number): array => $number % 10 < 5 ? [] : ['power']],
            '100 products, 500 problems' => [100, 500, 10, fn (): array => ['photo', 'description', 'power']],
            '1000 products, 2000 problems' => [1000, 2000, 10, fn (): array => []],
        ];
    }

    /**
     * @param  callable(int): list<string>  $problems
     */
    #[Test]
    #[DataProvider('sizes')]
    public function the_table_stays_usable_at_every_size(int $count, int $expected, int $unmappedCategories, callable $problems): void
    {
        $this->mapToolCategories($this->account, from: $unmappedCategories);
        $this->products($count, $problems);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $startedAt = microtime(true);
        $page = $this->page();
        $openMs = (microtime(true) - $startedAt) * 1000;
        $openQueries = count(DB::getQueryLog());

        $startedAt = microtime(true);
        $page->call('setProblemFilter', $page->get('problemGroups')[0]['key']);
        $switchMs = (microtime(true) - $startedAt) * 1000;
        DB::disableQueryLog();

        $this->assertSame($expected, array_sum(array_column($page->get('problemGroups'), 'count')));

        $confirmations = 0;
        $startedAt = microtime(true);

        while (($open = collect($page->get('problemGroups'))->firstWhere('proposals', '>', 0)) !== null) {
            if ($page->get('problemFilter') !== $open['key']) {
                $page->call('setProblemFilter', $open['key']);
            }

            $page->callAction('acceptShownProposals');
            $confirmations++;
            $this->assertLessThanOrEqual(2, $confirmations, 'A category and a set are two decisions, however many products there are.');
        }

        $acceptMs = (microtime(true) - $startedAt) * 1000;
        $left = array_sum(array_column($page->get('problemGroups'), 'count'));

        fwrite(STDOUT, PHP_EOL.sprintf(
            '%d products, %d problems: open %d ms (%d queries), switch %d ms, %d confirmations %d ms, left for a person %d',
            $count, $expected, $openMs, $openQueries, $switchMs, $confirmations, $acceptMs, $left,
        ).PHP_EOL);

        $this->assertLessThan(200, $openQueries);
    }

    #[Test]
    public function the_number_of_queries_does_not_depend_on_the_number_of_products(): void
    {
        $this->products(20, fn (): array => ['photo', 'power']);
        $this->index();
        $twenty = $this->countIndexQueries();

        foreach (range(1, 100) as $number) {
            $ids[] = $this->newProduct('Дрилі', 'EXTRA-'.$number)->id;
        }
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $this->configuration->id, $ids);

        $this->assertSame($twenty, $this->countIndexQueries());
    }

    private function countIndexQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->index();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** @return list<Product> */
    private function products(int $count, callable $problems): array
    {
        return $this->toolProducts($this->workspace, $this->actor, $this->configuration, $count, $problems);
    }

    private function newProduct(string $category, string $sku = 'NEW-1'): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'sku' => $sku,
            'name' => $category.' нова',
            'category_id' => $this->toolCategories[$category]->id,
        ]);
    }

    private function index(): ProductChannelProblemIndex
    {
        return app(ProductChannelProblemReadService::class)->index(
            $this->actor,
            $this->workspace,
            $this->account,
            $this->configuration->id,
            SyncRun::withoutWorkspaceScope()->latest('completed_at')->value('id'),
        );
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $this->account->id]);
    }
}
