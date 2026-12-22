<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Enums\UserRole;
use App\Filament\Pages\Sources\ManageOdooBrands;
use App\Models\Brand;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceBrandMapping;
use App\Models\SourceRecord;
use App\Models\User;
use App\Services\Sources\Odoo\Exceptions\OdooAccessDeniedException;
use App\Services\Sources\Odoo\OdooBrandMappingService;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooBrandMappingTest extends TestCase
{
    use CreatesBrandFixtures;
    use CreatesConnectorAccountFixtures;
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    private DataSource $source;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->source = $this->odooSource();
        $this->manager = $this->staff([
            WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_PRODUCTS,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function equal_names_are_only_suggested(): void
    {
        $chicco = $this->brandFixture($this->source->workspace, 'chicco');
        $product = $this->product();
        $this->record(1, 113, 'Chicco', $product);
        $this->record(2, 113, 'Chicco');
        $this->record(3, null, null);

        $this->assertSame([[
            'external_id' => '113',
            'name' => 'Chicco',
            'products' => 2,
            'brand_id' => null,
            'suggested_brand_id' => (string) $chicco->id,
            'not_brand' => false,
        ]], $this->service()->rows($this->source));
        $this->assertSame(0, $this->service()->fillProducts($this->source));
        $this->assertNull($product->fresh()->brand_id);
    }

    #[Test]
    public function the_merchant_confirms_and_creates_brands_on_the_page(): void
    {
        $chicco = $this->brandFixture($this->source->workspace, 'Chicco');
        $withoutBrand = $this->product();
        $ownBrand = $this->product($this->brandFixture($this->source->workspace, 'Own')->id);
        $new = $this->product();
        $fromOneC = $this->product(null, (string) Str::uuid());
        $this->record(1, 113, 'Chicco', $withoutBrand);
        $this->record(2, 113, 'Chicco', $ownBrand);
        $this->record(3, 7, 'Medivon', $new);
        $this->record(4, 113, 'Chicco', $fromOneC);

        Livewire::actingAs($this->manager)
            ->test(ManageOdooBrands::class)
            ->assertSet('data.brands.b113', (string) $chicco->id)
            ->assertSet('data.brands.b7', null)
            ->assertSee(__('odoo.brands.status.suggested'))
            ->assertSee(__('odoo.brands.status.missing'))
            ->callAction('createMissing')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified(__('odoo.brands.notifications.saved', ['saved' => 2, 'filled' => 2]))
            ->assertSee(__('odoo.brands.status.confirmed'))
            ->assertDontSee(__('odoo.brands.status.suggested'))
            ->assertDontSee(__('odoo.brands.status.missing'));

        $medivon = Brand::withoutWorkspaceScope()->where('name', 'Medivon')->sole();
        $this->assertSame((string) $chicco->id, $withoutBrand->fresh()->brand_id);
        $this->assertSame((string) $medivon->id, $new->fresh()->brand_id);
        $this->assertSame('Own', $ownBrand->fresh()->brand->name);
        $this->assertNull($fromOneC->fresh()->brand_id);
        $this->assertSame($this->manager->id, SourceBrandMapping::withoutWorkspaceScope()->firstOrFail()->confirmed_by_user_id);
    }

    #[Test]
    public function a_new_card_gets_the_confirmed_brand_even_after_the_odoo_name_changes(): void
    {
        $chicco = $this->brandFixture($this->source->workspace, 'Chicco');
        $this->record(1, 113, 'Chicco');
        $this->service()->confirm($this->manager, $this->source->workspace, $this->source, ['113' => (string) $chicco->id]);
        $record = $this->record(2, 113, 'Chicco Italia');

        $product = app(OdooIntakeQueueService::class)->createCard(
            $this->manager,
            $this->source->workspace,
            $this->source,
            $record,
            ['name' => 'New card'],
        );

        $this->assertSame((string) $chicco->id, $product->brand_id);
    }

    #[Test]
    public function an_inactive_brand_is_not_given_to_products(): void
    {
        $chicco = $this->brandFixture($this->source->workspace, 'Chicco');
        $this->record(1, 113, 'Chicco');
        $this->service()->confirm($this->manager, $this->source->workspace, $this->source, ['113' => (string) $chicco->id]);
        $chicco->update(['is_active' => false]);
        $product = $this->product();
        $record = $this->record(2, 113, 'Chicco', $product);

        $this->assertSame(0, $this->service()->fillProducts($this->source));
        $this->assertNull($this->service()->brandIdFor($record));
        $this->assertNull($product->fresh()->brand_id);
    }

    #[Test]
    public function a_value_that_is_not_a_brand_is_never_created_or_given_to_products(): void
    {
        $this->brandFixture($this->source->workspace, 'Старый');
        $discontinued = $this->product();
        $old = $this->product();
        $new = $this->product();
        $this->record(1, 767, 'Снято', $discontinued);
        $this->record(2, 383, 'Старый', $old);
        $this->record(3, 7, 'Medivon', $new);

        Livewire::actingAs($this->manager)
            ->test(ManageOdooBrands::class)
            ->set('data.brands.b767', OdooBrandMappingService::NOT_BRAND)
            ->set('data.brands.b383', OdooBrandMappingService::NOT_BRAND)
            ->callAction('createMissing')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified(__('odoo.brands.notifications.saved', ['saved' => 3, 'filled' => 1]))
            ->assertSet('data.brands.b767', OdooBrandMappingService::NOT_BRAND)
            ->assertSee(__('odoo.brands.status.not_brand'))
            ->assertDontSee(__('odoo.brands.status.suggested'))
            ->callAction('createMissing')
            ->call('save')
            ->assertNotified(__('odoo.brands.notifications.saved', ['saved' => 0, 'filled' => 0]));

        $this->assertFalse(Brand::withoutWorkspaceScope()->where('name', 'Снято')->exists());
        $this->assertNull($discontinued->fresh()->brand_id);
        $this->assertNull($old->fresh()->brand_id);
        $this->assertSame('Medivon', $new->fresh()->brand->name);
        $this->assertNull($this->service()->brandIdFor($this->record(4, 767, 'Снято')));
    }

    #[Test]
    public function products_that_still_have_a_not_brand_are_listed_and_not_changed(): void
    {
        $workspace = $this->source->workspace;
        $wrongBrand = $this->brandFixture($workspace, 'снято');
        $rightBrand = $this->brandFixture($workspace, 'Верес');
        $wrong = $this->product((string) $wrongBrand->id);
        $notLinked = $this->product((string) $wrongBrand->id);
        $corrected = $this->product((string) $rightBrand->id);
        $this->record(1, 767, 'Снято', $wrong);
        $this->record(2, 767, 'Снято', $corrected);

        Livewire::actingAs($this->manager)
            ->test(ManageOdooBrands::class)
            ->assertDontSee(__('odoo.brands.wrong_products.heading'))
            ->set('data.brands.b767', OdooBrandMappingService::NOT_BRAND)
            ->call('save')
            ->assertSee(__('odoo.brands.wrong_products.heading'))
            ->assertCanSeeTableRecords([$wrong, $notLinked])
            ->assertCanNotSeeTableRecords([$corrected])
            ->set('data.brands.b767', null)
            ->call('save')
            ->assertDontSee(__('odoo.brands.wrong_products.heading'));

        $this->assertSame((string) $wrongBrand->id, $wrong->fresh()->brand_id);
        $this->assertSame((string) $rightBrand->id, $corrected->fresh()->brand_id);
    }

    #[Test]
    public function a_renamed_value_has_to_be_decided_again(): void
    {
        $workspace = $this->source->workspace;
        $record = $this->record(1, 239, 'Модный');
        $this->service()->confirm($this->manager, $workspace, $this->source, ['239' => OdooBrandMappingService::NOT_BRAND]);
        $this->assertTrue($this->service()->rows($this->source)[0]['not_brand']);

        $record->update(['source_snapshot' => ['brand' => 'Модный карапуз'] + $record->source_snapshot]);
        $this->assertFalse($this->service()->rows($this->source)[0]['not_brand']);

        $this->service()->confirm($this->manager, $workspace, $this->source, ['239' => OdooBrandMappingService::CREATE]);
        $this->assertSame('Модный карапуз', SourceBrandMapping::withoutWorkspaceScope()->sole()->brand->name);

        $this->service()->confirm($this->manager, $workspace, $this->source, ['239' => null]);
        $this->assertSame(0, SourceBrandMapping::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function changing_products_needs_the_product_permission(): void
    {
        $this->record(1, 113, 'Chicco');

        $this->expectException(OdooAccessDeniedException::class);
        $this->service()->confirm(
            $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]),
            $this->source->workspace,
            $this->source,
            ['113' => OdooBrandMappingService::CREATE],
        );
    }

    private function service(): OdooBrandMappingService
    {
        return app(OdooBrandMappingService::class);
    }

    /** @param  list<string>  $permissions */
    private function staff(array $permissions): User
    {
        $user = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->source->workspace, $user, $permissions);

        return $user;
    }

    private function product(?string $brandId = null, ?string $onecGuid = null): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->source->workspace_id,
            'onec_guid' => $onecGuid,
            'sku' => 'P-'.Str::random(8),
            'name' => 'Product',
            'brand_id' => $brandId,
            'is_active' => true,
        ]);
    }

    private function record(int $id, ?int $brandId, ?string $brand, ?Product $product = null): SourceRecord
    {
        return SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $this->source->workspace_id,
            'data_source_id' => $this->source->id,
            'external_model' => 'product.template',
            'external_id' => (string) $id,
            'sku' => 'S-'.$id,
            'intake_state' => SourceRecordIntakeState::Queued,
            'product_id' => $product?->id,
            'source_snapshot' => ['name' => 'Odoo '.$id, 'variant_count' => 1, 'brand' => $brand, 'brand_odoo_id' => $brandId],
            'source_hash' => hash('sha256', (string) $id),
        ]);
    }
}
