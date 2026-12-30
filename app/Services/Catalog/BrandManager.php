<?php

namespace App\Services\Catalog;

use App\Enums\MediaAssetType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\MediaAsset;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\Brands\BrandAddress;
use App\Services\Catalog\Brands\BrandProposals;
use App\Services\Catalog\Brands\BrandSourceRegistry;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Catalog\Countries;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BrandManager
{
    public function __construct(
        private readonly WorkspaceAuthorization $authorization,
        private readonly BrandSourceRegistry $sources,
        private readonly BrandProposals $proposals,
    ) {}

    public function create(
        User $actor,
        Workspace $workspace,
        string $name,
        ?string $shortDescription = null,
        bool $active = true,
        ?string $logoMediaAssetId = null,
        ?string $countryCode = null,
        ?string $websiteUrl = null,
        bool $siteTakesFacts = false,
    ): Brand {
        return DB::transaction(function () use ($actor, $workspace, $name, $shortDescription, $active, $logoMediaAssetId, $countryCode, $websiteUrl, $siteTakesFacts): Brand {
            $lockedWorkspace = $this->lockWorkspaceAndAuthorize($actor, $workspace);
            $displayName = $this->validatedDisplayName($name);

            if ($this->exactNameQuery($lockedWorkspace, $displayName)->exists()) {
                throw ValidationException::withMessages([
                    'name' => 'Бренд із точно такою назвою вже існує.',
                ]);
            }

            $logoMediaAssetId = $this->validatedLogoMediaAssetId($lockedWorkspace, $logoMediaAssetId);

            $brand = Brand::withoutWorkspaceScope()->create([
                'workspace_id' => $lockedWorkspace->id,
                'name' => $displayName,
                'logo_media_asset_id' => $logoMediaAssetId,
                'short_description' => $this->nullableTrimmedText($shortDescription),
                'country_code' => $this->validatedCountryCode($countryCode),
                'website_url' => $this->validatedWebsiteUrl($websiteUrl),
                'is_active' => $active,
            ]);
            $this->sources->siteChanged($brand, $actor, $siteTakesFacts);

            return $brand;
        });
    }

    /** @param array{name:mixed,logo_media_asset_id?:mixed,short_description?:mixed,country_code?:mixed,website_url?:mixed,site_takes_facts?:bool,is_active?:mixed} $data */
    public function update(
        User $actor,
        Workspace $workspace,
        Brand $brand,
        array $data,
    ): Brand {
        return DB::transaction(function () use ($actor, $workspace, $brand, $data): Brand {
            $lockedWorkspace = $this->lockWorkspaceAndAuthorize($actor, $workspace);
            $lockedBrand = Brand::withoutWorkspaceScope()
                ->where('workspace_id', $lockedWorkspace->id)
                ->whereKey($brand->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedBrand instanceof Brand) {
                throw new AuthorizationException('This action is unauthorized.');
            }

            $displayName = $this->validatedDisplayName((string) ($data['name'] ?? ''));

            if ($displayName !== (string) $lockedBrand->name
                && $this->isUsedBySourceOwnedProduct($lockedWorkspace, $lockedBrand)
            ) {
                throw ValidationException::withMessages([
                    'name' => 'Назву бренду не можна змінити, поки бренд використовується товарами з авторитетним джерелом 1С.',
                ]);
            }

            if ($displayName !== (string) $lockedBrand->name
                && $this->exactNameQuery($lockedWorkspace, $displayName, (string) $lockedBrand->id)->exists()
            ) {
                throw ValidationException::withMessages([
                    'name' => 'Бренд із точно такою назвою вже існує.',
                ]);
            }

            $logoMediaAssetId = array_key_exists('logo_media_asset_id', $data)
                ? $this->validatedLogoMediaAssetId(
                    $lockedWorkspace,
                    filled($data['logo_media_asset_id']) ? (string) $data['logo_media_asset_id'] : null,
                )
                : $lockedBrand->logo_media_asset_id;

            $previousUrl = $lockedBrand->website_url;
            $lockedBrand->update([
                'name' => $displayName,
                'logo_media_asset_id' => $logoMediaAssetId,
                'short_description' => $this->nullableTrimmedText($data['short_description'] ?? $lockedBrand->short_description),
                'country_code' => array_key_exists('country_code', $data)
                    ? $this->validatedCountryCode($data['country_code'])
                    : $lockedBrand->country_code,
                'website_url' => array_key_exists('website_url', $data)
                    ? $this->validatedWebsiteUrl($data['website_url'])
                    : $lockedBrand->website_url,
                'is_active' => array_key_exists('is_active', $data)
                    ? (bool) $data['is_active']
                    : (bool) $lockedBrand->is_active,
                'category_id' => array_key_exists('category_id', $data)
                    ? $this->validatedCategoryId($lockedWorkspace, $data['category_id'])
                    : $lockedBrand->category_id,
            ]);

            if ($lockedBrand->wasChanged('website_url')) {
                $this->sources->siteChanged($lockedBrand, $actor, (bool) ($data['site_takes_facts'] ?? false), $previousUrl);
            }
            $this->proposals->refresh($lockedBrand);

            return $lockedBrand->refresh();
        });
    }

    private function validatedCategoryId(Workspace $workspace, mixed $categoryId): ?int
    {
        if (blank($categoryId)) {
            return null;
        }
        if (! Category::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey((int) $categoryId)->exists()) {
            throw ValidationException::withMessages(['category_id' => __('categories_page.unknown_category')]);
        }

        return (int) $categoryId;
    }

    public function assign(
        User $actor,
        Workspace $workspace,
        Product $product,
        ?string $brandId,
    ): Product {
        return DB::transaction(function () use ($actor, $workspace, $product, $brandId): Product {
            $lockedWorkspace = $this->lockWorkspaceAndAuthorize($actor, $workspace);
            $lockedProduct = Product::withoutWorkspaceScope()
                ->where('workspace_id', $lockedWorkspace->id)
                ->whereKey($product->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedProduct instanceof Product) {
                throw new AuthorizationException('This action is unauthorized.');
            }

            $brandId = filled($brandId) ? (string) $brandId : null;
            $currentBrandId = filled($lockedProduct->brand_id) ? (string) $lockedProduct->brand_id : null;

            if ($brandId === $currentBrandId) {
                return $lockedProduct->fresh(['brand']);
            }

            if ($this->isSourceOwned($lockedProduct)) {
                throw ValidationException::withMessages([
                    'brand_id' => 'Бренд товару з авторитетним джерелом 1С доступний лише для перегляду.',
                ]);
            }

            if ($brandId !== null) {
                $target = Brand::withoutWorkspaceScope()
                    ->where('workspace_id', $lockedWorkspace->id)
                    ->whereKey($brandId)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (! $target instanceof Brand) {
                    throw ValidationException::withMessages([
                        'brand_id' => 'Оберіть активний бренд поточного робочого простору.',
                    ]);
                }
            }

            $lockedProduct->update(['brand_id' => $brandId]);

            return $lockedProduct->fresh(['brand']);
        });
    }

    /**
     * Applies a merchant-confirmed source correspondence. Only fills an empty Brand: a Brand that is
     * already set, a 1C-owned Product and an inactive Brand are left as they are.
     */
    public function fillEmptyFromSource(Workspace $workspace, int $productId, string $brandId): bool
    {
        return DB::transaction(function () use ($workspace, $productId, $brandId): bool {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();

            $brand = Brand::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereKey($brandId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();
            $product = Product::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereKey($productId)
                ->whereNull('brand_id')
                ->lockForUpdate()
                ->first();

            if ($brand === null || $product === null || $this->isSourceOwned($product)) {
                return false;
            }

            return $product->update(['brand_id' => $brand->id]);
        });
    }

    /** @return array<string, string> */
    public function selectableOptions(string $workspaceId, ?string $currentBrandId = null): array
    {
        return Brand::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where(function ($query) use ($currentBrandId): void {
                $query->where('is_active', true);

                if (is_string($currentBrandId) && $currentBrandId !== '') {
                    $query->orWhere('id', $currentBrandId);
                }
            })
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    private function lockWorkspaceAndAuthorize(User $actor, Workspace $workspace): Workspace
    {
        $lockedWorkspace = Workspace::query()
            ->whereKey($workspace->id)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $this->authorization->allows($actor, $lockedWorkspace, WorkspacePermissions::MANAGE_PRODUCTS)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $lockedWorkspace;
    }

    private function isUsedBySourceOwnedProduct(Workspace $workspace, Brand $brand): bool
    {
        $sourceOwnedProductExists = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('brand_id', $brand->id)
            ->whereNotNull('onec_guid')
            ->exists();

        if ($sourceOwnedProductExists) {
            return true;
        }

        return ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('onec_guid')
            ->whereIn(
                'product_id',
                Product::withoutWorkspaceScope()
                    ->select('id')
                    ->where('workspace_id', $workspace->id)
                    ->where('brand_id', $brand->id),
            )
            ->exists();
    }

    private function isSourceOwned(Product $product): bool
    {
        return filled($product->onec_guid)
            || ProductVariant::withoutWorkspaceScope()
                ->where('workspace_id', $product->workspace_id)
                ->where('product_id', $product->id)
                ->whereNotNull('onec_guid')
                ->exists();
    }

    private function exactNameQuery(Workspace $workspace, string $name, ?string $excludeBrandId = null): Builder
    {
        $query = Brand::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id);

        if (DB::getDriverName() === 'mysql') {
            $query->whereRaw('BINARY name = ?', [$name]);
        } else {
            $query->where('name', $name);
        }

        if ($excludeBrandId !== null) {
            $query->whereKeyNot($excludeBrandId);
        }

        return $query;
    }

    private function validatedDisplayName(string $name): string
    {
        $displayName = trim($name);

        if ($displayName === '') {
            throw ValidationException::withMessages([
                'name' => 'Поле назви обов\'язкове.',
            ]);
        }

        if (mb_strlen($displayName) > 255) {
            throw ValidationException::withMessages([
                'name' => 'Поле назви не може містити більше 255 символів.',
            ]);
        }

        return $displayName;
    }

    private function validatedLogoMediaAssetId(Workspace $workspace, ?string $mediaAssetId): ?string
    {
        if ($mediaAssetId === null || $mediaAssetId === '') {
            return null;
        }

        $asset = MediaAsset::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($mediaAssetId)
            ->whereNull('parent_media_asset_id')
            ->where('asset_type', MediaAssetType::Image->value)
            ->lockForUpdate()
            ->first();

        if (! $asset instanceof MediaAsset) {
            throw ValidationException::withMessages([
                'logo_media_asset_id' => 'Оберіть Original зображення поточного робочого простору.',
            ]);
        }

        return (string) $asset->id;
    }

    private function validatedCountryCode(mixed $code): ?string
    {
        if (blank($code)) {
            return null;
        }
        if (! is_string($code) || ! Countries::isKnown($code)) {
            throw ValidationException::withMessages(['country_code' => __('brand_card.errors.country')]);
        }

        return $code;
    }

    private function validatedWebsiteUrl(mixed $url): ?string
    {
        $url = $this->nullableTrimmedText($url);
        if ($url === null) {
            return null;
        }
        $url = preg_match('#^https?://#i', $url) === 1 ? $url : 'https://'.$url;
        if (mb_strlen($url) > 512 || BrandAddress::parse($url) === null) {
            throw ValidationException::withMessages(['website_url' => __('brand_card.errors.address')]);
        }

        return $url;
    }

    private function nullableTrimmedText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
