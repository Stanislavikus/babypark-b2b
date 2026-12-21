<?php

namespace App\Services\Sources\Odoo;

use App\Enums\PriceListItemStatus;
use App\Enums\PriceListStatus;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Pricing\MasterOfferMutationService;
use Illuminate\Support\Facades\Log;

/**
 * Applies Odoo template list_price once at card creation (contract §4 — net-of-VAT storage:
 * list_price is taken as-is until Odoo confirms VAT semantics; see odoo.initial_price.list_price_vat_assumption).
 */
final class OdooTemplateInitialPriceApplicator
{
    public function __construct(
        private readonly MasterOfferMutationService $masterOfferMutation,
    ) {}

    /**
     * @param  array<string, mixed>  $sourceSnapshot
     */
    public function applyFromTemplateSnapshot(
        User $actor,
        Workspace $workspace,
        Product $product,
        array $sourceSnapshot,
    ): void {
        $sellNet = $this->sellNetFromSnapshot($sourceSnapshot);

        if ($sellNet === null) {
            return;
        }

        $product->loadMissing('variants');

        foreach ($product->variants as $variant) {
            if (! $variant instanceof ProductVariant) {
                continue;
            }

            if ($this->variantHasBasePrice($workspace, $variant)) {
                continue;
            }

            try {
                $this->masterOfferMutation->setPrice(
                    $actor,
                    $workspace,
                    $product,
                    $variant,
                    null,
                    null,
                    null,
                    $sellNet,
                    null,
                );
            } catch (\Throwable $exception) {
                Log::warning('Odoo initial list_price apply failed', [
                    'product_id' => $product->id,
                    'variant_id' => $variant->id,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $sourceSnapshot
     */
    public function sellNetFromSnapshot(array $sourceSnapshot): ?string
    {
        if (! array_key_exists('list_price', $sourceSnapshot)) {
            return null;
        }

        $raw = $sourceSnapshot['list_price'];

        if ($raw === null || $raw === '' || $raw === false) {
            return null;
        }

        if (is_string($raw) && ! is_numeric($raw)) {
            return null;
        }

        if (! is_int($raw) && ! is_float($raw) && ! (is_string($raw) && is_numeric($raw))) {
            return null;
        }

        $normalized = number_format((float) $raw, 2, '.', '');

        if (bccomp($normalized, '0.00', 2) <= 0) {
            return null;
        }

        return $normalized;
    }

    public function variantHasBasePrice(Workspace $workspace, ProductVariant $variant): bool
    {
        $defaultLists = PriceList::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('is_default', true)
            ->where('status', PriceListStatus::Active)
            ->pluck('id');

        if ($defaultLists->isEmpty()) {
            return false;
        }

        return PriceListItem::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereIn('price_list_id', $defaultLists)
            ->where('product_variant_id', $variant->id)
            ->where('quantity_min', 1)
            ->where('status', PriceListItemStatus::Active)
            ->whereNull('valid_from')
            ->whereNull('valid_until')
            ->exists();
    }
}
