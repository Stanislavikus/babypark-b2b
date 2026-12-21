<?php

namespace Tests\Feature\Sources\Odoo;

use App\Console\Commands\SourcesOdooApplyInitialPriceCommand;
use App\Enums\PriceListStatus;
use App\Exceptions\Pricing\PriceNotAvailableException;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\MasterProductDraftCreator;
use App\Services\Pricing\PriceResolver;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesPricingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1eInitialPriceTest extends TestCase
{
    use CreatesPricingFixtures;
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac {
        CreatesPricingFixtures::defaultWorkspace insteadof InteractsWithWorkspaceRbac;
    }
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
    }

    private function soleDefaultPriceList(Workspace $workspace): PriceList
    {
        PriceList::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('is_default', true)
            ->update(['is_default' => false]);

        return $this->createPriceList($workspace, isDefault: true);
    }

    private function intakeManager(Workspace $workspace): User
    {
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo intake + pricing',
            [
                WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
                WorkspacePermissions::MANAGE_PRODUCTS,
            ],
        );
        $this->assignRoleToMembership($membership, $role);

        return $membership->user;
    }

    private function queueTemplate(
        $source,
        string $externalId,
        array $snapshotExtras = [],
    ): SourceRecord {
        $upserter = app(SourceRecordUpserter::class);
        $snapshot = array_merge([
            'name' => 'Priced item',
            'variant_count' => 1,
            'create_date' => '2026-12-01 09:00:00',
            'active' => true,
        ], $snapshotExtras);

        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-'.$externalId,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Priced item', 'variant_count' => 1],
            snapshot: $snapshot,
        ));

        return SourceRecord::withoutWorkspaceScope()->where('external_id', $externalId)->firstOrFail();
    }

    #[Test]
    public function create_card_applies_base_price_from_list_price(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $this->soleDefaultPriceList($workspace);

        $record = $this->queueTemplate($source, '901', ['list_price' => 88.5]);
        $product = app(OdooIntakeQueueService::class)->createCard($user, $workspace, $source, $record, ['name' => 'Priced']);

        $variant = $product->variants()->firstOrFail();
        $resolved = app(PriceResolver::class)->resolveDefault($variant);
        $this->assertSame(88.50, $resolved->regularNetPrice);
    }

    #[Test]
    public function zero_list_price_skips_price_but_creates_card(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $this->soleDefaultPriceList($workspace);

        $record = $this->queueTemplate($source, '9020', ['list_price' => 0]);
        $product = app(OdooIntakeQueueService::class)->createCard($user, $workspace, $source, $record, ['name' => 'Zero']);
        $variant = $product->variants()->firstOrFail();
        $this->expectException(PriceNotAvailableException::class);
        app(PriceResolver::class)->resolveDefault($variant);
    }

    #[Test]
    public function non_numeric_list_price_skips_price_but_creates_card(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $this->soleDefaultPriceList($workspace);

        $record = $this->queueTemplate($source, '9021', ['list_price' => 'bad']);
        $product = app(OdooIntakeQueueService::class)->createCard($user, $workspace, $source, $record, ['name' => 'Bad']);
        $this->expectException(PriceNotAvailableException::class);
        app(PriceResolver::class)->resolveDefault($product->variants()->firstOrFail());
    }

    #[Test]
    public function set_price_failure_still_creates_card_and_logs_warning(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);

        PriceList::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->update([
                'is_default' => false,
                'status' => PriceListStatus::Inactive,
            ]);

        $record = $this->queueTemplate($source, '903', ['list_price' => 55]);
        Log::spy();

        $product = app(OdooIntakeQueueService::class)->createCard($user, $workspace, $source, $record, ['name' => 'No list']);

        $this->assertInstanceOf(Product::class, $product);
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    #[Test]
    public function family_create_applies_template_price_to_every_variant(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $this->soleDefaultPriceList($workspace);
        $upserter = app(SourceRecordUpserter::class);

        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: 'fam-price',
            externalUid: null,
            parentExternalId: null,
            sku: null,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Family', 'variant_count' => 2],
            snapshot: ['name' => 'Family', 'variant_count' => 2, 'list_price' => 42, 'create_date' => '2026-12-01 09:00:00'],
        ));

        foreach (['v-a', 'v-b'] as $index => $variantId) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_VARIANT,
                externalId: $variantId,
                externalUid: null,
                parentExternalId: 'fam-price',
                sku: 'FAM-'.$index,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'Var '.$index],
                snapshot: ['name' => 'Var '.$index, 'create_date' => '2026-12-01 09:00:00'],
            ));
        }

        $template = SourceRecord::withoutWorkspaceScope()->where('external_id', 'fam-price')->firstOrFail();
        $product = app(OdooIntakeQueueService::class)->createCard($user, $workspace, $source, $template, ['name' => 'Family card']);

        foreach ($product->variants as $variant) {
            $resolved = app(PriceResolver::class)->resolveDefault($variant);
            $this->assertSame(42.00, $resolved->regularNetPrice);
        }
    }

    #[Test]
    public function apply_initial_price_command_supports_dry_run_without_writing(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $this->soleDefaultPriceList($workspace);

        $product = app(MasterProductDraftCreator::class)->create($workspace, [
            'name' => 'Linked without price',
            'sku' => 'CMD-DRY',
        ]);
        $record = $this->queueTemplate($source, '904', ['list_price' => 77]);
        $record->forceFill(['product_id' => $product->id])->save();
        $variant = $product->variants()->firstOrFail();

        Artisan::call(SourcesOdooApplyInitialPriceCommand::class, [
            '--source' => (string) $source->id,
            '--user' => (string) $user->id,
            '--dry-run' => true,
        ]);

        $this->assertStringContainsString('applied=1', Artisan::output());
        $this->expectException(PriceNotAvailableException::class);
        app(PriceResolver::class)->resolveDefault($variant);
    }

    #[Test]
    public function apply_initial_price_command_is_idempotent(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $this->soleDefaultPriceList($workspace);

        $product = app(MasterProductDraftCreator::class)->create($workspace, [
            'name' => 'Linked for command',
            'sku' => 'CMD-IDEM',
        ]);
        $record = $this->queueTemplate($source, '904b', ['list_price' => 77]);
        $record->forceFill(['product_id' => $product->id])->save();

        Artisan::call(SourcesOdooApplyInitialPriceCommand::class, [
            '--source' => (string) $source->id,
            '--user' => (string) $user->id,
        ]);

        $variant = $product->variants()->firstOrFail();
        $this->assertSame(77.00, app(PriceResolver::class)->resolveDefault($variant)->regularNetPrice);

        Artisan::call(SourcesOdooApplyInitialPriceCommand::class, [
            '--source' => (string) $source->id,
            '--user' => (string) $user->id,
        ]);

        $this->assertStringContainsString('skipped=1', Artisan::output());
    }
}
