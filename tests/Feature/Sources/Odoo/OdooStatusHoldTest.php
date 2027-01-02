<?php

namespace Tests\Feature\Sources\Odoo;

use App\Jobs\Sources\PushOdooStatusJob;
use App\Models\AdobeProductCategory;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\DataSource;
use App\Models\OdooStatusHold;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Write\OdooStatusRecheck;
use App\Services\Sources\Odoo\Write\OdooStatusWriteBackService;
use App\Services\Sources\Odoo\Write\OdooWriteBackAdobeResolver;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesOdooWriteReadyFixtures;
use Tests\TestCase;

/** When the sections of the store are not known for certain, nothing is sent and Odoo keeps its former text. */
final class OdooStatusHoldTest extends TestCase
{
    use CreatesOdooWriteReadyFixtures;
    use RefreshDatabase;

    private DataSource $source;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->bindFakeOdooTransport();
        URL::forceRootUrl('https://platform.example');
        URL::forceScheme('https');
        $this->source = $this->createOdooWriteReadySource([42])['source'];
        $this->product = $this->createPlainProduct(Workspace::query()->findOrFail($this->source->workspace_id), 'DRILL-1', 'Дриль');
        $this->linkProductToOdooTemplate($this->source, $this->product, 42);
    }

    private function store(string $name, bool $isEnabled = true): ConnectorAccount
    {
        return ConnectorAccount::withoutWorkspaceScope()->create(['workspace_id' => $this->source->workspace_id, 'name' => $name, 'is_enabled' => $isEnabled,
            'connector_definition_id' => ConnectorDefinition::query()->where('code', 'adobe_commerce')->value('id'), 'auth_profile' => 'integration_token',
            'base_url' => 'https://magento.example', 'credentials' => ['access_token' => 'fixture'], 'settings' => []]);
    }

    private function nameStore(?ConnectorAccount $store): void
    {
        $this->source->refresh()->update(['settings' => [...$this->source->settings, OdooWriteBackAdobeResolver::STORE => $store?->id]]);
    }

    /** @return string|null why it is held, null when it was sent */
    private function push(): ?string
    {
        $before = count($this->odooTransport->recorded);
        $result = app(OdooStatusWriteBackService::class)->pushAutomated($this->product->fresh());
        $held = OdooStatusHold::withoutWorkspaceScope()->where('product_id', $this->product->id)->value('reason');
        $this->assertSame($held === null ? 1 : 0, count($this->odooTransport->recorded) - $before);
        $this->assertSame($held, $result->skipReason);

        return $held;
    }

    private function sentText(): string
    {
        return json_decode((string) array_last($this->odooTransport->recorded)['body'], true)['magento_categories'];
    }

    #[Test]
    public function another_store_is_never_taken_instead_of_the_named_one(): void
    {
        [$named, $other] = [$this->store('B store'), $this->store('A store')];
        $this->placeInMagento($this->product, $other, ['10' => 'Чуже']);
        $this->placeInMagento($this->product, $named, ['10' => 'Інструменти > Дрилі', '12' => 'Акції']);

        $this->assertSame('store_ambiguous', $this->push());

        $this->nameStore($named);
        $named->update(['is_enabled' => false]);
        $this->assertSame('store_disabled', $this->push());

        $named->update(['is_enabled' => true]);
        $this->odooTransport->pushJson(200, ['result' => ['status' => 'applied']]);
        $this->assertNull($this->push());
        $this->assertSame("Інструменти / Дрилі\nАкції", $this->sentText());
    }

    #[Test]
    public function a_single_store_needs_no_setting_but_a_single_store_switched_off_holds(): void
    {
        $store = $this->store('Only', isEnabled: false);
        $this->placeInMagento($this->product, $store, ['10' => 'Дрилі']);
        $this->assertSame('store_disabled', $this->push());
    }

    #[Test]
    public function a_missing_or_partial_path_holds_the_whole_call_and_then_the_whole_set_is_compared_anew(): void
    {
        $store = $this->store('Only');
        $this->assertSame('category_unresolved', $this->push());

        $this->placeInMagento($this->product, $store, ['10' => 'Інструменти > Дрилі', '12' => 'Акції']);
        $section = AdobeProductCategory::withoutWorkspaceScope()->where('external_category_id', '12')->sole();
        $broken = [
            'category_missing' => [['missing_since' => now()]],
            'path_incomplete' => [['breadcrumb' => ''], ['breadcrumb' => '12', 'name' => null], ['breadcrumb' => 'Акції', 'level' => 3]],
        ];
        foreach ($broken as $reason => $cases) {
            foreach ($cases as $case) {
                $section->update($case);
                $this->assertSame($reason, $this->push(), json_encode($case));
                $section->update(['missing_since' => null, 'breadcrumb' => 'Акції', 'name' => 'Акції', 'level' => 2]);
            }
        }

        $this->odooTransport->pushJson(200, ['result' => ['status' => 'applied']]);
        $this->assertNull($this->push());
        $this->assertSame("Інструменти / Дрилі\nАкції", $this->sentText());
    }

    #[Test]
    public function a_changed_section_is_noticed_without_a_touch_of_the_product(): void
    {
        Bus::fake([PushOdooStatusJob::class]);
        $this->assertSame([1, 0], [app(OdooStatusRecheck::class)->run($this->source), app(OdooStatusRecheck::class)->run($this->source, onlyHeld: true)]);
        Bus::assertDispatchedTimes(PushOdooStatusJob::class, 1);

        $this->source->update(['settings' => [...$this->source->settings, 'write_enabled' => false]]);
        $this->assertSame(0, app(OdooStatusRecheck::class)->run($this->source));
    }
}
