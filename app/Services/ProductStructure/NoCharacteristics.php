<?php

namespace App\Services\ProductStructure;

use App\Enums\CharacteristicState;
use App\Models\AdobeProductAttributeLineage;
use App\Models\FieldMapping;
use App\Models\ProductCharacteristic;
use App\Support\Connectors\AdobePaaS\AdobeMagentoAttributeSetMaterializationPolicy;

/** Fields that stand in a product type but ask nothing about the product: nobody has to fill them. */
final class NoCharacteristics
{
    public function __construct(private readonly AdobeMagentoAttributeSetMaterializationPolicy $policy) {}

    /**
     * Fields made from attributes of a store that the store fills itself, like the date of a record, and second fields for what
     * the platform keeps already: when the brand is sent as «manufacturer», the field «manufacturer» is no question.
     *
     * @return array<string, true> codes
     */
    public function codes(string $workspaceId): array
    {
        $codes = [];
        foreach (AdobeProductAttributeLineage::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->distinct()->pluck('last_external_field_key') as $key) {
            if ($this->policy->isSystemOrExcludedAttribute((string) $key)) {
                $codes[$this->policy->internalFieldCode((string) $key)] = true;
            }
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
