<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Catalog\Exceptions\ProductVariantIdentityException;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class ProductVariantIdentityMutationService
{
    public function __construct(
        private readonly WorkspaceAuthorization $authorization,
    ) {}

    public function update(
        User $actor,
        Workspace $workspace,
        Product $product,
        ProductVariant $variant,
        ?string $sku,
        ?string $gtin,
    ): ProductVariant {
        return DB::transaction(function () use ($actor, $workspace, $product, $variant, $sku, $gtin): ProductVariant {
            $lockedWorkspace = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();

            if (! $this->authorization->allows($actor, $lockedWorkspace, WorkspacePermissions::MANAGE_PRODUCTS)) {
                throw new AuthorizationException('This action is unauthorized.');
            }

            $lockedProduct = Product::withoutWorkspaceScope()
                ->where('workspace_id', $lockedWorkspace->id)
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedVariant = ProductVariant::withoutWorkspaceScope()
                ->where('workspace_id', $lockedWorkspace->id)
                ->where('product_id', $lockedProduct->id)
                ->whereKey($variant->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertManuallyEditable($lockedProduct);

            $normalizedSku = filled($sku) ? trim($sku) : null;
            $normalizedGtin = filled($gtin) ? trim($gtin) : null;

            if ($normalizedSku !== null && mb_strlen($normalizedSku) > 255) {
                throw ProductVariantIdentityException::skuTooLong();
            }

            if ($normalizedGtin !== null && mb_strlen($normalizedGtin) > 255) {
                throw ProductVariantIdentityException::gtinTooLong();
            }

            if ($normalizedSku !== null) {
                $this->assertSkuAvailable($lockedWorkspace->id, $normalizedSku, $lockedVariant->id);
            }

            $lockedVariant->sku = $normalizedSku;
            $lockedVariant->barcode_ean = $normalizedGtin;
            $lockedVariant->save();

            return $lockedVariant->fresh();
        });
    }

    public function suggestSkuFromParentAndOptionCode(Product $product, string $optionCode): string
    {
        $parentSku = trim((string) ($product->sku ?? ''));

        if ($parentSku === '') {
            return strtoupper($optionCode);
        }

        return $parentSku.'-'.trim($optionCode);
    }

    private function assertManuallyEditable(Product $product): void
    {
        if (filled($product->onec_guid)) {
            throw ProductVariantIdentityException::sourceOwned();
        }

        $hasSourceVariant = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->whereNotNull('onec_guid')
            ->exists();

        if ($hasSourceVariant) {
            throw ProductVariantIdentityException::sourceOwned();
        }
    }

    private function assertSkuAvailable(string $workspaceId, string $sku, int $variantId): void
    {
        $productCollision = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('sku', $sku)
            ->exists();

        if ($productCollision) {
            throw ProductVariantIdentityException::duplicateSku($sku);
        }

        $variantCollision = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('sku', $sku)
            ->where('id', '!=', $variantId)
            ->exists();

        if ($variantCollision) {
            throw ProductVariantIdentityException::duplicateSku($sku);
        }
    }
}
