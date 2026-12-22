<?php

namespace App\Services\Sources\Odoo;

use App\Models\Brand;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceBrandMapping;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\BrandManager;
use App\Services\Sources\Odoo\Exceptions\OdooAccessDeniedException;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Odoo brand (by its Odoo id) to Master Brand. The merchant confirms every pair: a name only suggests.
 * A confirmed pair fills products without a brand and never replaces a brand that is already set.
 */
final class OdooBrandMappingService
{
    public const string CREATE = 'create';

    /** The value is not a brand: never suggested, created or given to products. */
    public const string NOT_BRAND = 'not_brand';

    public function __construct(
        private readonly OdooConnectorAccess $access,
        private readonly WorkspaceAuthorization $authorization,
        private readonly BrandManager $brandManager,
    ) {}

    public function canManage(User $user, Workspace $workspace): bool
    {
        return $this->authorization->allows($user, $workspace, WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS)
            && $this->authorization->allows($user, $workspace, WorkspacePermissions::MANAGE_PRODUCTS);
    }

    /**
     * @return list<array{external_id: string, name: string, products: int, brand_id: ?string, suggested_brand_id: ?string, not_brand: bool}>
     */
    public function rows(DataSource $source): array
    {
        $odooId = "CAST(json_extract(source_snapshot, '$.brand_odoo_id') AS UNSIGNED)";
        $groups = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->whereNotNull('source_snapshot->brand_odoo_id')
            ->groupByRaw($odooId)
            ->selectRaw("{$odooId} as odoo_brand_id, COUNT(*) as products, MAX(id) as sample_id")
            ->toBase()
            ->get();

        $samples = SourceRecord::withoutWorkspaceScope()
            ->whereIn('id', $groups->pluck('sample_id'))
            ->get(['id', 'source_snapshot'])
            ->keyBy('id');
        $mappings = $this->mappings($source);
        $notBrands = $this->notBrands($source);
        $brandsByName = [];

        foreach ($this->activeBrands($source) as $brand) {
            $brandsByName[$this->comparable((string) $brand->name)][] = (string) $brand->id;
        }

        $rows = [];

        foreach ($groups as $group) {
            $externalId = (string) $group->odoo_brand_id;
            $name = trim((string) ($samples->get($group->sample_id)?->source_snapshot['brand'] ?? ''));

            if ($externalId === '0' || $name === '') {
                continue;
            }

            // The decision was about that name. A renamed source value has to be looked at again.
            $notBrand = isset($notBrands[$externalId])
                && $this->comparable($notBrands[$externalId]) === $this->comparable(mb_substr($name, 0, 255));
            $sameName = $notBrand ? [] : ($brandsByName[$this->comparable($name)] ?? []);
            $rows[] = [
                'external_id' => $externalId,
                'name' => $name,
                'products' => (int) $group->products,
                'brand_id' => $mappings[$externalId] ?? null,
                'suggested_brand_id' => count($sameName) === 1 ? $sameName[0] : null,
                'not_brand' => $notBrand,
            ];
        }

        usort($rows, static fn (array $left, array $right): int => strcoll($left['name'], $right['name']));

        return $rows;
    }

    /**
     * @param  array<array-key, ?string>  $choices  Odoo brand id => Brand UUID, self::CREATE, self::NOT_BRAND or null to remove the decision
     * @return array{saved: int, filled: int}
     */
    public function confirm(User $actor, Workspace $workspace, DataSource $source, array $choices): array
    {
        if ((string) $source->workspace_id !== (string) $workspace->id || ! $this->canManage($actor, $workspace)) {
            throw new OdooAccessDeniedException;
        }

        $rows = array_column($this->rows($source), null, 'external_id');

        $saved = DB::transaction(function () use ($actor, $workspace, $source, $choices, $rows): int {
            $saved = 0;

            foreach ($choices as $externalId => $choice) {
                $row = $rows[(string) $externalId] ?? null;

                if ($row === null || (string) $choice === ($row['not_brand'] ? self::NOT_BRAND : (string) $row['brand_id'])) {
                    continue;
                }

                $key = [
                    'workspace_id' => $workspace->id,
                    'data_source_id' => $source->id,
                    'external_id' => (string) $externalId,
                ];

                if (blank($choice)) {
                    SourceBrandMapping::withoutWorkspaceScope()->where($key)->delete();
                    $saved++;

                    continue;
                }

                $brandId = match ($choice) {
                    self::CREATE => (string) $this->brandManager->create($actor, $workspace, $row['name'])->id,
                    self::NOT_BRAND => null,
                    default => $this->activeBrandId($workspace, (string) $choice, (string) $externalId),
                };

                SourceBrandMapping::withoutWorkspaceScope()->updateOrCreate($key, [
                    'external_name' => mb_substr($row['name'], 0, 255),
                    'brand_id' => $brandId,
                    'confirmed_by_user_id' => $actor->id,
                ]);
                $saved++;
            }

            return $saved;
        });

        return ['saved' => $saved, 'filled' => $this->fillProducts($source)];
    }

    public function brandIdFor(SourceRecord $record): ?string
    {
        $externalId = $record->source_snapshot['brand_odoo_id'] ?? null;

        if (! is_int($externalId)) {
            return null;
        }

        $brandId = SourceBrandMapping::withoutWorkspaceScope()
            ->where('workspace_id', $record->workspace_id)
            ->where('data_source_id', $record->data_source_id)
            ->where('external_id', (string) $externalId)
            ->value('brand_id');

        return $brandId !== null && Brand::withoutWorkspaceScope()->whereKey($brandId)->where('is_active', true)->exists()
            ? (string) $brandId
            : null;
    }

    /**
     * Products that still carry a brand named like a value marked as not a brand. Read only: nothing is cleared here.
     *
     * @return Builder<Product>
     */
    public function productsWithNotBrands(DataSource $source): Builder
    {
        $names = [];

        foreach ($this->rows($source) as $row) {
            if ($row['not_brand']) {
                $names[$this->comparable($row['name'])] = true;
            }
        }

        $brandIds = $names === [] ? [] : Brand::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->get(['id', 'name'])
            ->filter(fn (Brand $brand): bool => isset($names[$this->comparable((string) $brand->name)]))
            ->modelKeys();

        return Product::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->whereIn('brand_id', $brandIds);
    }

    /** Fills linked products that have no brand yet. */
    public function fillProducts(DataSource $source): int
    {
        $mappings = $this->mappings($source);

        if ($mappings === []) {
            return 0;
        }

        $filled = 0;
        $workspace = $source->workspace()->firstOrFail();

        SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->whereIn('product_id', Product::withoutWorkspaceScope()
                ->select('id')
                ->where('workspace_id', $source->workspace_id)
                ->whereNull('brand_id'))
            ->select(['id', 'product_id', 'source_snapshot'])
            ->chunkById(200, function ($records) use ($workspace, $mappings, &$filled): void {
                foreach ($records as $record) {
                    $brandId = $mappings[(string) ($record->source_snapshot['brand_odoo_id'] ?? '')] ?? null;

                    if ($brandId !== null
                        && $this->brandManager->fillEmptyFromSource($workspace, (int) $record->product_id, $brandId)) {
                        $filled++;
                    }
                }
            });

        return $filled;
    }

    /** @return array<array-key, string> Odoo brand id => Brand UUID */
    private function mappings(DataSource $source): array
    {
        return SourceBrandMapping::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->whereNotNull('brand_id')
            ->pluck('brand_id', 'external_id')
            ->all();
    }

    /** @return array<array-key, string> Odoo brand id => name at the time of the decision */
    private function notBrands(DataSource $source): array
    {
        return SourceBrandMapping::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->whereNull('brand_id')
            ->pluck('external_name', 'external_id')
            ->all();
    }

    /** @return iterable<Brand> */
    private function activeBrands(DataSource $source): iterable
    {
        return Brand::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('is_active', true)
            ->get(['id', 'name']);
    }

    private function activeBrandId(Workspace $workspace, string $brandId, string $externalId): string
    {
        $exists = Brand::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($brandId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'data.brands.b'.$externalId => __('odoo.brands.validation.brand_unavailable'),
            ]);
        }

        return $brandId;
    }

    private function comparable(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
