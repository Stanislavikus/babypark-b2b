<?php

namespace Tests\Concerns;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCategoryCandidate;
use App\Support\Sync\SyncExternalContext;
use Illuminate\Support\Str;

/**
 * A channel of a tool shop with a chosen number of problems per product.
 * Another trade on purpose: nothing in the table of the channel may depend on what a shop sells.
 */
trait BuildsChannelProblemScenarios
{
    use CreatesBrandFixtures;
    use CreatesConnectorAccountFixtures;

    private const array TOOL_CATEGORIES = [
        'Дрилі', 'Перфоратори', 'Болгарки', 'Лобзики', 'Шурупокрути',
        'Компресори', 'Генератори', 'Викрутки', 'Рулетки', 'Драбини',
    ];

    /** @var array<string, Category> */
    private array $toolCategories = [];

    private ?AdobeProductAttributeSet $toolSet = null;

    /** @return array{0: ConnectorAccount, 1: SyncConfiguration} */
    private function toolShopChannel(Workspace $workspace): array
    {
        $account = $this->createConnectorAccount(overrides: [
            'auth_profile' => 'test_adobe_products_export_sync_support',
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));
        $parent = Category::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'name' => 'Інструменти']);
        $this->toolSet = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => app(ConnectorDiscoverySourceResolver::class)->resolve($account)->id,
            'provider_attribute_set_id' => 9,
            'name' => 'Інструмент',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        $inStore = [];

        foreach (self::TOOL_CATEGORIES as $position => $name) {
            $externalId = (string) (100 + $position);
            $this->toolCategories[$name] = Category::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'parent_id' => $parent->id,
                'name' => $name,
            ]);
            $this->storeCategory($account, $externalId, $name);

            foreach (range(1, 4) as $number) {
                $inStore[] = new RemoteCatalogItemCandidate("{$externalId}-{$number}", "STORE-{$externalId}-{$number}", $name, externalAttributeSetId: 9, categories: [
                    new RemoteCatalogItemCategoryCandidate($externalId),
                ]);
            }
        }

        $scans = app(RemoteCatalogScanService::class);
        $scan = $scans->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            count($inStore),
        );
        $scans->append($scan, $inStore);
        $scans->publish($scan);

        return [$account, $configuration];
    }

    private function storeCategory(ConnectorAccount $account, string $externalId, string $name, string $parent = 'Інструменти'): AdobeProductCategory
    {
        return AdobeProductCategory::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'external_category_id' => $externalId,
            'parent_external_category_id' => '2',
            'name' => $name,
            'provider_path' => '1/2/'.$externalId,
            'breadcrumb' => $parent.' > '.$name,
            'level' => 3,
            'position' => 1,
            'is_active' => true,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    /** Products of these categories have a category and a set in the store already. */
    private function mapToolCategories(ConnectorAccount $account, int $from = 0): void
    {
        foreach (array_slice(self::TOOL_CATEGORIES, $from, null, true) as $position => $name) {
            ConnectorCategoryMapping::withoutWorkspaceScope()->create([
                'workspace_id' => $account->workspace_id,
                'connector_account_id' => $account->id,
                'category_id' => $this->toolCategories[$name]->id,
                'external_category_id' => (string) (100 + $position),
                'adobe_product_attribute_set_id' => $this->toolSet->id,
            ]);
        }
    }

    /**
     * @param  callable(int): list<string>  $problems  of "photo", "description", "power" for the product with this number
     * @return list<Product>
     */
    private function toolProducts(Workspace $workspace, User $actor, SyncConfiguration $configuration, int $count, callable $problems): array
    {
        $brand = $this->brandFixture($workspace, 'Майстер');
        $products = [];
        $missing = [];

        foreach (range(0, $count - 1) as $number) {
            $missing[$number] = $problems($number);
            $products[] = Product::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'onec_guid' => (string) Str::uuid(),
                'sku' => sprintf('TOOL-%04d', $number),
                'name' => self::TOOL_CATEGORIES[$number % 10].' '.sprintf('%04d', $number),
                'category_id' => $this->toolCategories[self::TOOL_CATEGORIES[$number % 10]]->id,
                'brand_id' => $brand->id,
                'description' => in_array('description', $missing[$number], true) ? null : 'Опис інструмента',
                'images' => in_array('photo', $missing[$number], true) ? null : json_encode(['https://cdn.example.test/tool.jpg'], JSON_THROW_ON_ERROR),
                'is_active' => true,
            ]);
        }

        app(ProductChannelSelectionService::class)->add($actor, $workspace, $configuration->id, array_column($products, 'id'));
        $this->toolCheck($workspace, $actor, $configuration, $products, $missing);

        return $products;
    }

    /**
     * @param  list<Product>  $products
     * @param  array<int, list<string>>  $missing
     */
    private function toolCheck(Workspace $workspace, User $actor, SyncConfiguration $configuration, array $products, array $missing): SyncRun
    {
        $configuration->refresh();
        $run = SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'initiated_by_user_id' => $actor->id,
            'configuration_snapshot' => [],
            'completed_at' => now(),
            'finished_at' => now(),
        ]);
        $mapped = ConnectorCategoryMapping::withoutWorkspaceScope()
            ->where('connector_account_id', $configuration->connector_account_id)
            ->pluck('category_id')
            ->all();

        foreach ($products as $number => $product) {
            $findings = in_array($product->category_id, $mapped, true) ? [] : [
                ['code' => SyncPreviewFindingCode::MissingCategoryMapping->value, 'subject' => (string) $product->id],
                ['code' => SyncPreviewFindingCode::AttributeSetUnconfigured->value, 'subject' => (string) $product->id],
            ];

            if (in_array('power', $missing[$number], true)) {
                $findings[] = [
                    'code' => SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing->value,
                    'subject' => $product->sku,
                    'context' => ['attribute_codes' => 'power', 'attribute_labels' => 'Потужність'],
                ];
            }

            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspace->id,
                'sync_run_id' => $run->id,
                'product_id' => $product->id,
                'outcome' => $findings === [] ? SyncPreviewOutcome::Ready : SyncPreviewOutcome::Blocked,
                'findings' => $findings,
            ]);
        }

        return $run;
    }
}
