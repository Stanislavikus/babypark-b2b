<?php

namespace App\Services\ProductStructure;

use App\Enums\CharacteristicState;
use App\Enums\ConnectorSchemaFieldDisposition;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\FieldMapping;
use App\Models\ProductCharacteristic;
use App\Support\Connectors\AdobePaaS\AdobeMagentoAttributeSetMaterializationPolicy;

/** Fields that stand in a product type but ask nothing about the product: nobody has to fill them. */
final class NoCharacteristics
{
    /** The only standard attributes of Magento that say something about the goods. */
    private const FACTS_OF_A_STORE = ['weight', 'country_of_manufacture', 'color', 'manufacturer'];

    public function __construct(private readonly AdobeMagentoAttributeSetMaterializationPolicy $policy) {}

    /**
     * Fields made from attributes of a store that are no facts about the goods: what the store fills itself, prices, labels of
     * pictures, page layouts. The platform has classified every attribute of the store already (CH-010), this only reads it.
     * And second fields for what the platform keeps: when the brand is sent as «manufacturer», that field is no question.
     *
     * @return array<string, true> codes
     */
    public function codes(string $workspaceId): array
    {
        $codes = [];
        foreach (ConnectorSchemaFieldClassification::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereNotIn('external_field_key', self::FACTS_OF_A_STORE)
            ->where(static fn ($query) => $query->whereIn('disposition', [ConnectorSchemaFieldDisposition::SystemOrDedicatedOwner, ConnectorSchemaFieldDisposition::ProviderStandard])
                ->orWhere('reason_code', 'provider_ownership_not_proven'))
            ->distinct()->pluck('external_field_key') as $key) {
            $codes[$this->policy->internalFieldCode((string) $key)] = true;
        }
        $sent = FieldMapping::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereHas('fieldBinding', static fn ($binding) => $binding->withoutGlobalScopes()->whereNull('workspace_id'))
            ->distinct()->pluck('external_field_key');
        foreach ($sent as $key) {
            $codes[$this->policy->internalFieldCode((string) $key)] = true;
        }

        return $codes;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array<string, true>> product => ids of field definitions a person called not applicable
     */
    public function notApplicable(string $workspaceId, array $productIds): array
    {
        $result = [];
        foreach (ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('product_id', $productIds)
            ->where('state', CharacteristicState::NotApplicable)->get(['product_id', 'field_definition_id']) as $row) {
            $result[(int) $row->product_id][(string) $row->field_definition_id] = true;
        }

        return $result;
    }
}
