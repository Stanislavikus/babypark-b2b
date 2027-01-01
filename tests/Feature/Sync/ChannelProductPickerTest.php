<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductLifecycleStatus;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Filament\Tables\ChannelProductPickerTable;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncConfigurationProductSelection;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\ProductChannelSelectionService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\TableSelect\Livewire\TableSelectLivewireComponent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsChannelProblemScenarios;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class ChannelProductPickerTest extends TestCase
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
    public function the_catalog_is_shown_without_products_of_the_channel_archived_ones_and_other_workspaces(): void
    {
        $inChannel = $this->product('Дрилі', 'IN');
        $this->addToChannel($inChannel);
        $free = $this->product('Дрилі', 'FREE');
        $archived = $this->product('Дрилі', 'OLD', ['lifecycle_status' => ProductLifecycleStatus::Archived]);
        $foreign = $this->product(null, 'FOREIGN', ['workspace_id' => Workspace::query()->create(['name' => 'Other'])->id]);

        $this->picker()
            ->assertCanSeeTableRecords([$free])
            ->assertCanNotSeeTableRecords([$inChannel, $archived, $foreign]);
    }

    #[Test]
    public function products_are_found_by_text_and_by_a_category_with_its_subcategories(): void
    {
        $child = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Ударні',
            'parent_id' => $this->toolCategories['Дрилі']->id,
        ]);
        $drill = $this->product('Дрилі', 'DR-1');
        $impact = $this->product(null, 'DR-2', ['category_id' => $child->id]);
        $jigsaw = $this->product('Лобзики', 'JS-1');

        $this->picker()
            ->filterTable('category_id', [$this->toolCategories['Дрилі']->id])
            ->assertCanSeeTableRecords([$drill, $impact])
            ->assertCanNotSeeTableRecords([$jigsaw])
            ->resetTableFilters()
            ->searchTable('JS-1')
            ->assertCanSeeTableRecords([$jigsaw])
            ->assertCanNotSeeTableRecords([$drill, $impact]);
    }

    #[Test]
    public function more_than_two_hundred_products_are_added_at_once(): void
    {
        $now = now();
        $typeId = $this->product('Дрилі', 'TYPE')->product_type_id;
        Product::withoutWorkspaceScope()->insert(array_map(fn (int $number): array => [
            'workspace_id' => $this->workspace->id,
            'sku' => 'MANY-'.$number,
            'name' => 'Товар '.$number,
            'product_type_id' => $typeId,
            'created_at' => $now,
            'updated_at' => $now,
        ], range(1, 1200)));
        $ids = Product::withoutWorkspaceScope()->where('sku', 'like', 'MANY-%')->pluck('id')->map(strval(...))->all();

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $this->account->id])
            ->callAction('addProducts', ['product_ids' => $ids])
            ->assertHasNoActionErrors()
            ->assertSet('selectedProductCount', 1200);
    }

    #[Test]
    public function nothing_is_added_without_a_choice(): void
    {
        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $this->account->id])
            ->callAction('addProducts', ['product_ids' => []])
            ->assertHasActionErrors(['product_ids' => 'required']);

        $this->assertSame(0, SyncConfigurationProductSelection::withoutWorkspaceScope()->count());
    }

    private function picker(): Testable
    {
        return Livewire::actingAs($this->actor)->test(TableSelectLivewireComponent::class, [
            'tableConfiguration' => base64_encode(ChannelProductPickerTable::class),
            'tableArguments' => ['workspace' => $this->workspace->id, 'configuration' => $this->configuration->id],
            'state' => [],
        ]);
    }

    private function addToChannel(Product $product): void
    {
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $this->configuration->id, [$product->id]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function product(?string $category, string $sku, array $attributes = []): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'sku' => $sku,
            'name' => 'Товар '.$sku,
            'category_id' => $category === null ? null : $this->toolCategories[$category]->id,
            ...$attributes,
        ]);
    }
}
