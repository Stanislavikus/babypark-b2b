<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncDataDomain;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Jobs\Connectors\SyncPreviewRunJob;
use App\Models\AdobeProductCategoryOverride;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\AdobeProductClassificationMutationService;
use App\Services\Sync\AdobeProductsExportRunStarter;
use App\Services\Sync\ProductChannelSelectionService;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPreviewCapability;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsChannelProblemScenarios;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Sync\CountingSyncPreviewCapability;
use Tests\TestCase;

final class ChangedChannelProductsCheckTest extends TestCase
{
    use BuildsChannelProblemScenarios;
    use ConfiguresSyncSupportProfiles;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    private ConnectorAccount $account;

    private SyncConfiguration $configuration;

    private CountingSyncPreviewCapability $capability;

    /** @var list<Product> */
    private array $products;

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
        $this->capability = new CountingSyncPreviewCapability;
        $this->app->instance(AdobeProductExportPreviewCapability::class, $this->capability);
        Queue::fake([SyncPreviewRunJob::class]);

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);
        [$this->account, $this->configuration] = $this->toolShopChannel($this->workspace);
        $this->mapToolCategories($this->account);
        $this->products = $this->toolProducts($this->workspace, $this->actor, $this->configuration, 5, fn (): array => []);
        SyncRunItem::withoutWorkspaceScope()->delete();
        SyncRun::withoutWorkspaceScope()->delete();
        $this->travel(1)->minutes();
        $this->check(onlyChanged: false);
        $this->assertCount(5, $this->capability->takePlanned());
        $this->travel(1)->minutes();
    }

    #[Test]
    public function only_a_changed_product_is_checked_and_the_check_still_answers_for_all(): void
    {
        $this->artisan('channels:check-changed-products')->assertSuccessful();
        Queue::assertPushed(SyncPreviewRunJob::class, 1);

        $this->products[2]->update(['description' => 'Новий опис']);
        $this->travel(1)->minutes();
        $run = $this->checkBySchedule();

        $this->assertSame([$this->products[2]->id], $this->capability->takePlanned());
        $this->assertSame(5, SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->count());

        $this->artisan('channels:check-changed-products')->assertSuccessful();
        $this->assertSame($run->id, $this->lastRun()->id);
    }

    #[Test]
    public function an_added_product_its_new_variant_and_its_deleted_value_are_changes(): void
    {
        $new = Product::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'sku' => 'NEW', 'name' => 'Дрилі нова']);
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $this->configuration->id, [$new->id]);
        $this->travel(1)->minutes();
        $this->checkBySchedule();
        $this->assertSame([$new->id], $this->capability->takePlanned());

        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id, 'product_id' => $this->products[0]->id,
            'onec_guid' => (string) Str::uuid(), 'sku' => 'NEW-VARIANT', 'is_active' => true,
        ]);
        $this->travel(1)->minutes();
        $this->checkBySchedule();
        $this->assertSame([$this->products[0]->id], $this->capability->takePlanned());

        ProductVariant::withoutWorkspaceScope()->whereKey($variant->id)->delete();
        $this->checkBySchedule();
        $this->assertSame([$this->products[0]->id], $this->capability->takePlanned());
    }

    #[Test]
    public function a_category_chosen_for_one_product_is_a_change_of_this_product(): void
    {
        app(AdobeProductClassificationMutationService::class)
            ->replaceProductCategoryOverrides($this->actor, $this->workspace, $this->account, $this->products[1], ['105']);
        $this->checkBySchedule();
        $this->assertSame([$this->products[1]->id], $this->capability->takePlanned());

        AdobeProductCategoryOverride::withoutWorkspaceScope()->delete();
        $this->checkBySchedule();
        $this->assertSame([$this->products[1]->id], $this->capability->takePlanned());
    }

    #[Test]
    public function another_structure_of_the_store_and_the_button_check_everything(): void
    {
        $this->capability->context = 'store with a new attribute';
        $this->checkBySchedule();
        $this->assertCount(5, $this->capability->takePlanned());

        $this->check(onlyChanged: false);
        $this->assertCount(5, $this->capability->takePlanned());
    }

    #[Test]
    public function the_store_is_asked_once_an_hour_also_when_it_does_not_answer(): void
    {
        $this->capability->storeReads = 0;
        $this->capability->storeAnswers = false;
        $this->artisan('channels:check-changed-products')->assertFailed();
        $this->travel(5)->minutes();
        $this->artisan('channels:check-changed-products')->assertSuccessful();
        $this->assertSame(1, $this->capability->storeReads);

        $this->capability->storeAnswers = true;
        $this->capability->context = 'store with a new attribute';
        $this->travel(60)->minutes();
        $this->checkBySchedule();
        $this->assertCount(5, $this->capability->takePlanned());
    }

    #[Test]
    public function replaced_automatic_checks_are_removed_and_checks_of_a_person_stay(): void
    {
        $byPerson = $this->lastRun();

        foreach (range(1, 3) as $number) {
            $this->products[0]->update(['description' => 'Опис '.$number]);
            $this->travel(1)->minutes();
            $this->checkBySchedule();
        }

        $this->assertSame([$byPerson->id, $this->lastRun()->id], SyncRun::withoutWorkspaceScope()->oldest('created_at')->pluck('id')->all());
        $this->assertSame(10, SyncRunItem::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function nothing_starts_before_the_first_check_or_soon_after_a_failed_one(): void
    {
        $this->products[0]->update(['description' => 'Новий опис']);
        $this->travel(1)->minutes();
        $this->lastRun()->update(['status' => SyncRunStatus::Failed, 'completed_at' => now()]);
        $this->artisan('channels:check-changed-products')->assertSuccessful();
        $this->assertSame(1, SyncRun::withoutWorkspaceScope()->count());

        SyncRunItem::withoutWorkspaceScope()->delete();
        SyncRun::withoutWorkspaceScope()->delete();
        $this->artisan('channels:check-changed-products')->assertSuccessful();
        $this->assertSame(0, SyncRun::withoutWorkspaceScope()->count());
    }

    private function checkBySchedule(): SyncRun
    {
        $this->artisan('channels:check-changed-products')->assertSuccessful();

        return $this->execute();
    }

    private function check(bool $onlyChanged): SyncRun
    {
        app(AdobeProductsExportRunStarter::class)->startPreview($this->actor, $this->workspace, $this->account->id, $onlyChanged);

        return $this->execute();
    }

    private function execute(): SyncRun
    {
        $run = $this->lastRun();
        $this->assertSame(SyncRunStatus::Queued, $run->status);
        app()->call([new SyncPreviewRunJob($this->workspace->id, $this->account->id, $run->id), 'handle']);
        $this->travel(1)->seconds();

        return $run->refresh();
    }

    private function lastRun(): SyncRun
    {
        return SyncRun::withoutWorkspaceScope()->latest('created_at')->latest('id')->firstOrFail();
    }
}
