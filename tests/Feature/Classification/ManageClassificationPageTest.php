<?php

namespace Tests\Feature\Classification;

use App\Filament\Pages\Sources\ManageClassification;
use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Models\Category;
use App\Models\CategoryCatalogue;
use App\Models\ClassificationDelivery;
use App\Models\ClassificationLink;
use App\Models\ClassificationReceiver;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductCategoryVersion;
use App\Models\User;
use App\Services\Catalog\CategoryTreeMutationService;
use App\Services\Catalog\Classification\CategoryDecision;
use App\Services\Catalog\Classification\CategoryState;
use App\Services\Classification\ClassificationReceivers;
use App\Services\Classification\DeliveryStatus;
use App\Services\Classification\ReceiverStatus;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Ai\AiTestCase;
use Tests\Support\CreatesOdooWriteReadyFixtures;

final class ManageClassificationPageTest extends AiTestCase
{
    use CreatesOdooWriteReadyFixtures;

    private User $actor;

    private DataSource $source;

    private Category $category;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS, WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($this->actor);
        $this->source = $this->createOdooWriteReadySource([])['source'];
        $this->category = app(CategoryTreeMutationService::class)->create($this->actor, $this->workspace, ['name' => 'Дрилі']);
        $this->product = new Product(['workspace_id' => $this->workspace->id, 'sku' => 'S1', 'name' => 'Дриль ударний', 'category_id' => $this->category->id, 'is_active' => true]);
        $this->product->decideCategory(CategoryDecision::byPerson($this->actor, 'card'))->save();
        $this->linkProductToOdooTemplate($this->source, $this->product, 1001);
    }

    private function receiver(): ClassificationReceiver
    {
        return app(ClassificationReceivers::class)->giveAccess($this->actor, $this->source, 'secret-key');
    }

    #[Test]
    public function a_person_saves_the_key_adds_products_and_switches_sending_on(): void
    {
        Livewire::test(ManageClassification::class)
            ->assertSee(__('classification.no_receiver'))
            ->callAction('access', ['key' => 'secret-key'])
            ->assertSee(__('classification.receiver.off'))
            ->assertSee(__('classification.locked'))
            ->assertDontSee('secret-key')
            ->callAction('add', arguments: ['category' => $this->category->id])
            ->assertSee('Дриль ударний')
            ->callAction('switch')
            ->assertSee(__('classification.receiver.active'))
            ->callAction('switch')
            ->assertSee(__('classification.receiver.off'));
        $this->assertSame(1, ClassificationLink::query()->where('is_open', true)->where('product_id', $this->product->id)->count());
    }

    #[Test]
    public function problems_are_grouped_by_cause_and_repeated_together(): void
    {
        $receiver = $this->receiver();
        $page = Livewire::test(ManageClassification::class)->callAction('add', arguments: ['category' => $this->category->id]);
        $receiver->refresh()->update(['status' => ReceiverStatus::Stopped, 'stop_reason' => 'unreachable']);
        ClassificationDelivery::query()->where('connection_id', $receiver->connection->id)->update(['status' => DeliveryStatus::Failed->value, 'reason' => 'version_conflict']);

        $page->call('$refresh')->assertSee(__('classification.reason.unreachable'))->assertSee(__('classification.reason.version_conflict'))
            ->call('repeat')->assertDontSee(__('classification.reason.version_conflict'));
    }

    #[Test]
    public function the_history_shows_the_path_of_that_time_and_lets_a_person_take_a_confirmation_back(): void
    {
        $this->receiver();
        Livewire::test(ManageClassification::class)->callAction('add', arguments: ['category' => $this->category->id]);
        $link = ClassificationLink::query()->sole();
        app(CategoryTreeMutationService::class)->update($this->actor, $this->workspace, $this->category->refresh(), ['name' => 'Перфоратори']);

        Livewire::withQueryParams(['link' => $link->id, 'version' => '1'])->test(ManageClassification::class)
            ->assertSee('Дрилі')->assertDontSee('Перфоратори')->assertSee($this->actor->name)
            ->call('revoke', 1)->assertSee(__('classification.state.revoked'));
        $this->assertSame([2, CategoryState::Revoked], [$this->product->refresh()->category_version, ProductCategoryVersion::query()->where('product_id', $this->product->id)->latest('version')->first()->state]);

        $catalogue = CategoryCatalogue::query()->sole();
        Livewire::withQueryParams(['catalog' => $catalogue->id, 'version' => '1'])->test(ManageClassification::class)->assertSee('Дрилі')->assertDontSee('Перфоратори');
        Livewire::withQueryParams(['catalog' => $catalogue->id])->test(ManageClassification::class)->assertSee('Перфоратори');
    }

    #[Test]
    public function one_who_cares_only_for_products_sees_the_history_but_manages_nothing(): void
    {
        $this->receiver();
        $this->actingAs($this->staff([WorkspacePermissions::MANAGE_PRODUCTS]));
        Livewire::test(ManageClassification::class)->assertOk()->assertActionHidden('access')->assertActionHidden('switch')->assertActionHidden('renew');
        Livewire::test(ManageClassification::class)->call('repeat')->assertForbidden();

        $this->actingAs($this->staff([]));
        Livewire::test(ManageClassification::class)->assertForbidden();
    }

    #[Test]
    public function another_company_opens_nothing_by_an_id(): void
    {
        $this->receiver();
        Livewire::test(ManageClassification::class)->callAction('add', arguments: ['category' => $this->category->id]);
        $link = ClassificationLink::query()->sole();
        $catalogue = CategoryCatalogue::query()->sole();

        // The records of another company: this one is asked for them by their ids.
        $other = $this->otherWorkspace();
        DB::table('classification_links')->update(['workspace_id' => $other->id]);
        DB::table('category_catalogues')->update(['workspace_id' => $other->id]);
        foreach ([['link' => $link->id], ['catalog' => $catalogue->id]] as $query) {
            Livewire::withQueryParams($query)->test(ManageClassification::class)->assertSee(__('classification.not_found'))->assertDontSee('Дрил');
        }
    }

    #[Test]
    public function the_page_of_odoo_leads_here(): void
    {
        Livewire::test(ManageOdooDataSource::class)->assertActionVisible('categories');
    }
}
