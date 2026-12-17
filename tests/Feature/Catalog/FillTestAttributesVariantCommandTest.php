<?php

namespace Tests\Feature\Catalog;

use App\Console\Commands\FillTestAttributesCommand;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetOverride;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\ConnectorCategoryMapping;
use App\Models\FieldBinding;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\VariantFieldValue;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Sync\SyncExternalContext;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\FieldDefinitionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\TestCase;

final class FillTestAttributesVariantCommandTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([WorkspaceSeeder::class, FieldDefinitionSeeder::class, ConnectorFoundationSeeder::class]);
        $this->configureAdobePaaSSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);
    }

    #[Test]
    public function apply_fills_variant_color_from_mapped_options_and_second_run_is_noop(): void
    {
        $fixture = $this->carseatsColorFixture(variantCount: 1);

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Carseats',
            '--sku-prefix' => 'BP-A3-',
            '--apply' => true,
        ])
            ->expectsOutputToContain('variants_found=1')
            ->expectsOutputToContain('variant_fields_filled=1')
            ->assertSuccessful();

        $colorValue = $this->variantColorValue($fixture['variant'], $fixture['colorBinding']);
        $this->assertContains($colorValue, ['blue', 'pink']);

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Carseats',
            '--sku-prefix' => 'BP-A3-',
            '--apply' => true,
        ])
            ->expectsOutputToContain('variant_fields_filled=0')
            ->assertSuccessful();
    }

    #[Test]
    public function apply_assigns_distinct_mapped_colors_for_multiple_variants(): void
    {
        $fixture = $this->carseatsColorFixture(variantCount: 2);

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Carseats',
            '--sku-prefix' => 'BP-A3-',
            '--apply' => true,
        ])->assertSuccessful();

        $firstColor = $this->variantColorValue($fixture['variants'][0], $fixture['colorBinding']);
        $secondColor = $this->variantColorValue($fixture['variants'][1], $fixture['colorBinding']);

        $this->assertNotSame($firstColor, $secondColor);
        $this->assertEqualsCanonicalizing(['blue', 'pink'], [$firstColor, $secondColor]);
    }

    #[Test]
    public function dry_run_reports_same_variant_counts_without_persisting_values(): void
    {
        $fixture = $this->carseatsColorFixture(variantCount: 1);

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Carseats',
            '--sku-prefix' => 'BP-A3-',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('variants_found=1')
            ->expectsOutputToContain('variant_fields_filled=1')
            ->assertSuccessful();

        $this->assertNull($this->variantColorValue($fixture['variant'], $fixture['colorBinding']));
    }

    #[Test]
    public function apply_assigns_variant_sku_when_missing_and_preserves_existing_sku(): void
    {
        $fixture = $this->carseatsColorFixture(
            variantCount: 2,
            firstVariantSku: '',
            secondVariantSku: 'BP-A3-KEEP',
        );

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Carseats',
            '--sku-prefix' => 'BP-A3-',
            '--apply' => true,
        ])
            ->expectsOutputToContain('variant_skus_assigned=1')
            ->assertSuccessful();

        $fixture['variants'][0]->refresh();
        $fixture['variants'][1]->refresh();

        $this->assertSame('BP-A3-001-V1', $fixture['variants'][0]->sku);
        $this->assertSame('BP-A3-KEEP', $fixture['variants'][1]->sku);
    }

    #[Test]
    public function apply_skips_variant_sku_assignment_when_candidate_collides(): void
    {
        $fixture = $this->carseatsColorFixture(
            variantCount: 1,
            firstVariantSku: '',
            productSku: 'BP-A3-900',
        );

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $fixture['product']->workspace_id,
            'product_id' => $fixture['product']->id,
            'sku' => 'BP-A3-900-V1',
            'is_active' => true,
        ]);

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Carseats',
            '--sku-prefix' => 'BP-A3-',
            '--apply' => true,
        ])
            ->expectsOutputToContain('variant_skus_skipped=1')
            ->assertSuccessful();

        $fixture['variant']->refresh();
        $this->assertSame('', (string) $fixture['variant']->sku);
    }

    /**
     * @param  int<1, 2>  $variantCount
     * @return array{
     *     product: Product,
     *     variant: ProductVariant,
     *     variants: list<ProductVariant>,
     *     colorBinding: FieldBinding,
     *     configuration: SyncConfiguration,
     * }
     */
    private function carseatsColorFixture(
        int $variantCount,
        string $firstVariantSku = 'BP-A3-001',
        ?string $secondVariantSku = null,
        string $productSku = 'BP-A3-001',
    ): array {
        $account = $this->createConnectorAccount();
        $workspaceId = $account->workspace_id;
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));

        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 20,
            'name' => 'Carseats',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $productType = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'code' => 'mg_type_carseats_a3',
            'localized_labels' => ['uk' => 'Carseats'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);

        $colorBinding = $this->productVariantBinding('color');
        $this->attachRequiredVariantField($workspaceId, $productType, $colorBinding);

        $mapping = FieldMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'sync_configuration_id' => $configuration->id,
            'field_binding_id' => $colorBinding->id,
            'external_field_key' => 'c_carseats_color',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        foreach ([['blue', '198'], ['pink', '197']] as [$internal, $external]) {
            FieldOptionMapping::withoutWorkspaceScope()->create([
                'workspace_id' => $workspaceId,
                'field_mapping_id' => $mapping->id,
                'internal_option_key' => $internal,
                'external_option_value' => $external,
            ]);
        }

        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'name' => 'A3 cat',
            'slug' => 'a3-'.Str::random(4),
            'is_active' => true,
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $productSku,
            'name' => 'A3 carseat',
            'product_type_id' => $productType->id,
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'category_id' => $category->id,
            'external_category_id' => '20',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        AdobeProductAttributeSetOverride::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'product_id' => $product->id,
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        $variants = [];
        $variants[] = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_id' => $product->id,
            'sku' => $firstVariantSku,
            'is_active' => true,
        ]);

        if ($variantCount > 1) {
            $variants[] = ProductVariant::withoutWorkspaceScope()->create([
                'workspace_id' => $workspaceId,
                'product_id' => $product->id,
                'sku' => $secondVariantSku ?? '',
                'is_active' => true,
            ]);
        }

        return [
            'product' => $product,
            'variant' => $variants[0],
            'variants' => $variants,
            'colorBinding' => $colorBinding,
            'configuration' => $configuration,
        ];
    }

    private function attachRequiredVariantField(
        string $workspaceId,
        ProductType $productType,
        FieldBinding $binding,
    ): void {
        $group = AttributeGroup::withoutWorkspaceScope()->firstOrCreate(
            ['workspace_id' => $workspaceId, 'code' => 'characteristics'],
            ['localized_labels' => ['uk' => 'Характеристики'], 'status' => 'active'],
        );

        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->firstOrCreate(
            [
                'workspace_id' => $workspaceId,
                'product_type_id' => $productType->id,
                'attribute_group_id' => $group->id,
            ],
            [
                'sort_order' => 100,
                'is_optional' => false,
                'default_active' => true,
            ],
        );

        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_type_id' => $productType->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);
    }

    private function variantColorValue(ProductVariant $variant, FieldBinding $colorBinding): ?string
    {
        $row = VariantFieldValue::withoutWorkspaceScope()
            ->where('variant_id', $variant->id)
            ->where('field_binding_id', $colorBinding->id)
            ->first();

        if ($row === null) {
            return null;
        }

        if (is_string($row->value_text) && $row->value_text !== '') {
            return $row->value_text;
        }

        if (is_array($row->value_jsonb) && $row->value_jsonb !== []) {
            return (string) ($row->value_jsonb[0] ?? null);
        }

        return null;
    }
}
