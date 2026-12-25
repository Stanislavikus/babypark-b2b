<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductChannelIntakeMode;
use App\Enums\ProductLifecycleStatus;
use App\Enums\SyncDataDomain;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Filament\Pages\Sync\ManageAdobeProductsExportSetup;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncConfigurationProductSelection;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\ProductChannelIntakeRuleService;
use App\Services\Sync\ProductChannelSelectionService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsChannelProblemScenarios;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class ProductChannelIntakeRuleTest extends TestCase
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

        Queue::fake();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);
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
    public function an_existing_channel_takes_nothing_by_itself(): void
    {
        $this->product('Дрилі');
        $this->artisan('channels:add-new-products')->assertSuccessful();

        $this->assertSame([], $this->inChannel());
    }

    #[Test]
    public function only_products_that_appear_after_the_rule_enter_the_channel(): void
    {
        $this->product('Дрилі');
        $revision = $this->configuration->configuration_revision;
        $this->save(ProductChannelIntakeMode::All);
        $this->assertSame($revision, $this->configuration->fresh()->configuration_revision, 'The rule itself does not make the last check outdated.');

        $new = $this->product('Перфоратори');
        $this->product('Лобзики', ['lifecycle_status' => ProductLifecycleStatus::Archived]);
        $this->artisan('channels:add-new-products')->assertSuccessful();

        $this->assertSame([$new->id], $this->inChannel());
    }

    #[Test]
    public function one_batch_starts_one_check_and_nothing_is_transferred(): void
    {
        $this->channelIsSetUp();
        $this->save(ProductChannelIntakeMode::All);

        foreach (range(1, 5) as $number) {
            $this->product('Дрилі');
        }

        $result = app(ProductChannelIntakeRuleService::class)->run($this->configuration->fresh());

        $this->assertSame(['added' => 5, 'check_started' => true], $result);
        $runs = SyncRun::withoutWorkspaceScope()->get();
        $this->assertCount(1, $runs);
        $this->assertSame(SyncRunMode::Preview, $runs[0]->mode);
        $this->assertSame(SyncRunStatus::Queued, $runs[0]->status);
        $this->assertSame(['added' => 0, 'check_started' => false], app(ProductChannelIntakeRuleService::class)->run($this->configuration->fresh()));
    }

    #[Test]
    public function a_check_that_could_not_start_is_started_later(): void
    {
        $this->save(ProductChannelIntakeMode::All);
        $this->product('Дрилі');
        $rules = app(ProductChannelIntakeRuleService::class);

        $this->assertSame(['added' => 1, 'check_started' => false], $rules->run($this->configuration->fresh()));
        $this->channelIsSetUp();
        $this->assertSame(['added' => 0, 'check_started' => true], $rules->run($this->configuration->fresh()));
        $this->assertSame(['added' => 0, 'check_started' => false], $rules->run($this->configuration->fresh()));
    }

    #[Test]
    public function conditions_combine_categories_with_their_subcategories_and_brands(): void
    {
        $parent = Category::withoutWorkspaceScope()->where('name', 'Інструменти')->sole();
        $brand = $this->brandFixture($this->workspace, 'Майстер');
        $this->save(ProductChannelIntakeMode::Conditions, [$parent->id], [$brand->id]);
        $matching = $this->product('Дрилі', ['brand_id' => $brand->id]);
        $this->product('Дрилі', ['brand_id' => $this->brandFixture($this->workspace, 'Інший')->id]);
        $late = $this->product(null, ['brand_id' => $brand->id]);

        $this->artisan('channels:add-new-products');
        $this->assertSame([$matching->id], $this->inChannel());

        // The category may be filled in later than the product appears.
        $late->update(['category_id' => $this->toolCategories['Рулетки']->id]);
        $this->artisan('channels:add-new-products');
        $this->assertSame([$matching->id, $late->id], $this->inChannel());
    }

    #[Test]
    public function a_product_a_person_removed_stays_out_until_a_person_adds_it(): void
    {
        $this->save(ProductChannelIntakeMode::All);
        $product = $this->product('Дрилі');
        $this->artisan('channels:add-new-products');
        $selection = app(ProductChannelSelectionService::class);

        $selection->remove($this->actor, $this->workspace, $this->configuration->id, [$product->id]);
        $this->artisan('channels:add-new-products');
        $this->assertSame([], $this->inChannel());

        $selection->add($this->actor, $this->workspace, $this->configuration->id, [$product->id]);
        $this->assertSame([$product->id], $this->inChannel());
        $this->assertDatabaseCount('sync_configuration_product_exclusions', 0);
    }

    #[Test]
    public function changing_the_conditions_keeps_what_new_means_and_switching_off_stops_everything(): void
    {
        $this->save(ProductChannelIntakeMode::Conditions, [$this->toolCategories['Дрилі']->id]);
        $waiting = $this->product('Рулетки');
        $this->save(ProductChannelIntakeMode::Conditions, [$this->toolCategories['Рулетки']->id]);
        $this->artisan('channels:add-new-products');
        $this->assertSame([$waiting->id], $this->inChannel());

        $this->save(ProductChannelIntakeMode::Manual);
        $this->product('Рулетки');
        $this->artisan('channels:add-new-products');
        $this->assertSame([$waiting->id], $this->inChannel());
        $this->assertNull($this->configuration->fresh()->new_products_rule);
    }

    #[Test]
    public function the_rule_stops_when_its_author_loses_the_permission(): void
    {
        $this->save(ProductChannelIntakeMode::All);
        $this->product('Дрилі');
        $this->actor->update(['is_active' => false]);

        $this->artisan('channels:add-new-products')->assertSuccessful();

        $this->assertSame([], $this->inChannel());
    }

    #[Test]
    public function conditions_cannot_be_empty_or_belong_to_another_workspace(): void
    {
        $foreign = Category::withoutWorkspaceScope()->create([
            'workspace_id' => Workspace::query()->create(['name' => 'Other'])->id,
            'name' => 'Foreign',
        ]);

        $this->expectException(ValidationException::class);
        $this->save(ProductChannelIntakeMode::Conditions, [$foreign->id]);
    }

    #[Test]
    public function a_person_without_the_permission_cannot_set_the_rule(): void
    {
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS]);

        $this->expectException(AuthorizationException::class);
        $this->save(ProductChannelIntakeMode::All);
    }

    #[Test]
    public function the_rule_is_set_in_the_settings_of_the_channel_and_not_above_the_table(): void
    {
        app()->setLocale('uk');

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $this->account->id])
            ->assertDontSee('newProductsRule');

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsExportSetup::class, ['account' => $this->account->id])
            ->assertSee('Зараз: ні, товари вибирає людина')
            ->callAction('newProductsRule', ['mode' => 'conditions', 'category_ids' => [$this->toolCategories['Дрилі']->id]])
            ->assertHasNoActionErrors()
            ->assertSee('Зараз: так, за категорією або брендом');

        $this->assertSame([$this->toolCategories['Дрилі']->id], $this->configuration->fresh()->new_products_rule['category_ids']);
    }

    private function channelIsSetUp(): void
    {
        $this->configuration->fresh()
            ->forceFill(['connector_execution_configuration' => ['attribute_set_id' => 9]])
            ->save();
    }

    /**
     * @param  list<int>  $categoryIds
     * @param  list<string>  $brandIds
     */
    private function save(ProductChannelIntakeMode $mode, array $categoryIds = [], array $brandIds = []): void
    {
        app(ProductChannelIntakeRuleService::class)->save($this->actor, $this->workspace, $this->configuration->id, $mode, $categoryIds, $brandIds);
    }

    /** @param  array<string, mixed>  $attributes */
    private function product(?string $category, array $attributes = []): Product
    {
        static $number = 0;
        $number++;

        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'sku' => 'NEW-'.$number,
            'name' => 'Товар '.$number,
            'category_id' => $category === null ? null : $this->toolCategories[$category]->id,
            ...$attributes,
        ]);
    }

    /** @return list<int> */
    private function inChannel(): array
    {
        return SyncConfigurationProductSelection::withoutWorkspaceScope()
            ->where('sync_configuration_id', $this->configuration->id)
            ->orderBy('product_id')
            ->pluck('product_id')
            ->all();
    }
}
