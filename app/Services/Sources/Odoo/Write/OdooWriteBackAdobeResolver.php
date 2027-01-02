<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection;

final class OdooWriteBackAdobeResolver
{
    /** The key of the settings of the source: the store whose sections are shown in Odoo. */
    public const string STORE = 'status_store_account_id';

    /**
     * The store a person has named, or the only one the shop has. Another store is never taken instead of it.
     *
     * @throws OdooStatusHeld when it is switched off or nobody has said which of several stores it is
     */
    public function statusStore(DataSource $source): ?ConnectorAccount
    {
        $stores = self::stores((string) $source->workspace_id);
        $named = ((array) $source->settings)[self::STORE] ?? null;
        if ($named === null && $stores->isEmpty()) {
            return null;
        }
        $store = $named === null && $stores->count() === 1 ? $stores->first() : $stores->find($named);

        return match (true) {
            $store === null => throw new OdooStatusHeld(OdooStatusHeld::STORE_AMBIGUOUS),
            ! $store->is_enabled => throw new OdooStatusHeld(OdooStatusHeld::STORE_DISABLED),
            default => $store,
        };
    }

    /** @return Collection<int, ConnectorAccount> every store of the shop, switched off ones included */
    public static function stores(string $workspaceId): Collection
    {
        return ConnectorAccount::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereHas('connectorDefinition', static fn ($query) => $query->where('code', 'adobe_commerce'))->orderBy('name')->get();
    }

    public function hasTrustedMagentoLink(Product $product, ConnectorAccount $adobeAccount): bool
    {
        if ($adobeAccount->connectorDefinition?->code !== 'adobe_commerce' || ! $adobeAccount->is_enabled) {
            return false;
        }

        $variantIds = $product->variants()->pluck('id')->all();

        return ExternalRecordLink::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('connector_account_id', $adobeAccount->id)
            ->where(function ($query) use ($product, $variantIds): void {
                $query->where('product_id', $product->id);

                if ($variantIds !== []) {
                    $query->orWhereIn('product_variant_id', $variantIds);
                }
            })
            ->get()
            ->contains(fn (ExternalRecordLink $link): bool => $link->hasTrustedIdentity());
    }
}
