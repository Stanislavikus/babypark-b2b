<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\PriceListItemStatus;
use App\Exceptions\Pricing\PriceNotAvailableException;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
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
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesPricingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1eNoAutoInitialPriceFromOdooTest extends TestCase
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

    private function intakeManager(Workspace $workspace): User
    {
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo intake manager',
            [
                WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
                WorkspacePermissions::MANAGE_PRODUCTS,
            ],
        );
        $this->assignRoleToMembership($membership, $role);

        return $membership->user;
    }

    private function ensureDefaultPriceList(Workspace $workspace): PriceList
    {
        PriceList::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('is_default', true)
            ->update(['is_default' => false]);

        return $this->createPriceList($workspace, isDefault: true);
    }

    /**
     * @param  array<string, mixed>  $snapshotExtras
     */
    private function queueTemplate($source, string $externalId, array $snapshotExtras): SourceRecord
    {
        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-'.$externalId,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Snapshot price only', 'variant_count' => 1],
            snapshot: array_merge([
                'name' => 'Snapshot price only',
                'variant_count' => 1,
                'create_date' => '2026-12-01 09:00:00',
                'active' => true,
            ], $snapshotExtras),
        ));

        return SourceRecord::withoutWorkspaceScope()->where('external_id', $externalId)->firstOrFail();
    }

    private function assertVariantHasNoMasterOfferPrice(Workspace $workspace, $variant, PriceList $defaultList): void
    {
        $this->assertFalse(
            PriceListItem::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('price_list_id', $defaultList->id)
                ->where('product_variant_id', $variant->id)
                ->where('quantity_min', 1)
                ->where('status', PriceListItemStatus::Active)
                ->exists(),
            'Expected no active price_list_items row for the variant (Master offer).',
        );

        $this->expectException(PriceNotAvailableException::class);
        app(PriceResolver::class)->resolveDefault($variant);
    }

    #[Test]
    public function create_card_does_not_apply_list_price_when_snapshot_has_odoo_default_one(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $defaultList = $this->ensureDefaultPriceList($workspace);

        $record = $this->queueTemplate($source, 'no-auto-1', ['list_price' => 1.0]);
        $product = app(OdooIntakeQueueService::class)->createCard($user, $workspace, $source, $record, ['name' => 'No auto 1']);

        $fresh = $record->fresh();
        $this->assertEquals(1.0, (float) ($fresh->source_snapshot['list_price'] ?? 0));

        $this->assertVariantHasNoMasterOfferPrice($workspace, $product->variants()->firstOrFail(), $defaultList);
    }

    #[Test]
    public function create_card_does_not_apply_list_price_when_snapshot_has_high_list_price(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->intakeManager($workspace);
        $defaultList = $this->ensureDefaultPriceList($workspace);

        $record = $this->queueTemplate($source, 'no-auto-5999', ['list_price' => 5999]);
        $product = app(OdooIntakeQueueService::class)->createCard($user, $workspace, $source, $record, ['name' => 'No auto 5999']);

        $fresh = $record->fresh();
        $this->assertSame(5999, $fresh->source_snapshot['list_price'] ?? null);

        $this->assertVariantHasNoMasterOfferPrice($workspace, $product->variants()->firstOrFail(), $defaultList);
    }
}
