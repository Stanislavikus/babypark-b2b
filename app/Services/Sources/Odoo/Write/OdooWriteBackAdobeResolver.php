<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\SyncConfigurationProductSelection;

final class OdooWriteBackAdobeResolver
{
    public function primaryAdobeAccount(Product $product): ?ConnectorAccount
    {
        $selection = SyncConfigurationProductSelection::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->whereHas('syncConfiguration.connectorAccount.connectorDefinition', function ($query): void {
                $query->where('code', 'adobe_commerce');
            })
            ->with('syncConfiguration.connectorAccount.connectorDefinition')
            ->orderBy('id')
            ->first();

        $account = $selection?->syncConfiguration?->connectorAccount;

        return $account instanceof ConnectorAccount && $account->is_enabled
            ? $account
            : $this->firstEnabledAdobeAccount($product);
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

    private function firstEnabledAdobeAccount(Product $product): ?ConnectorAccount
    {
        $definitionId = ConnectorDefinition::query()->where('code', 'adobe_commerce')->value('id');

        if ($definitionId === null) {
            return null;
        }

        return ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('connector_definition_id', $definitionId)
            ->where('is_enabled', true)
            ->orderBy('name')
            ->first();
    }
}
