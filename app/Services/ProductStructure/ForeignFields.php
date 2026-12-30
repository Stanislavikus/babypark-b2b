<?php

namespace App\Services\ProductStructure;

use App\Models\AdobeProductAttributeLineage;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Support\Connectors\AdobePaaS\AdobeMagentoAttributeSetMaterializationPolicy;

/**
 * Fields of a shop that belong only to other product types: «ISOFIX» of a stroller. A value left in such a field stays stored, but
 * names, texts, answers and searches must not use it. The default type holds the fields of all types and so proves nothing. A
 * field of the shop that never came from a set of a store and stands in no other type belongs to every product. A field made from an
 * attribute that has left its last set belongs to none.
 */
final class ForeignFields
{
    public function __construct(private readonly AdobeMagentoAttributeSetMaterializationPolicy $policy) {}

    /**
     * @param  list<string>  $typeIds
     * @return array<string, array<string, true>> type => ids of field definitions
     */
    public function of(string $workspaceId, array $typeIds): array
    {
        $types = ProductType::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('is_default', false)->pluck('id');
        if ($types->isEmpty() || $typeIds === []) {
            return [];
        }

        $placements = ProductTypeFieldPlacement::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('product_type_id', $types)
            ->get(['product_type_id', 'field_binding_id']);
        // Common fields of the platform, like a colour, speak of any product.
        $definitions = FieldBinding::withoutWorkspaceScope()->whereKey($placements->pluck('field_binding_id')->unique())
            ->whereHas('fieldDefinition', static fn ($query) => $query->withoutGlobalScopes()->where('workspace_id', $workspaceId))
            ->pluck('field_definition_id', 'id');
        $own = [];
        foreach ($placements as $placement) {
            if (isset($definitions[$placement->field_binding_id])) {
                $own[(string) $placement->product_type_id][(string) $definitions[$placement->field_binding_id]] = true;
            }
        }
        $all = array_replace([], ...array_values($own)) + $this->fromAttributes($workspaceId);

        return array_map(static fn (string $type): array => array_diff_key($all, $own[$type] ?? []), array_combine($typeIds, $typeIds));
    }

    /** @return array<string, true> ids of field definitions made from attributes of a store */
    private function fromAttributes(string $workspaceId): array
    {
        $codes = AdobeProductAttributeLineage::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->distinct()->pluck('last_external_field_key')
            ->map(fn ($key): string => $this->policy->internalFieldCode((string) $key));

        return FieldDefinition::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('code', $codes)
            ->pluck('id')->mapWithKeys(static fn ($id): array => [(string) $id => true])->all();
    }
}
