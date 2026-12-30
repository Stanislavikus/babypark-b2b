<?php

namespace App\Services\ProductStructure;

use App\Models\FieldBinding;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;

/**
 * Fields of a shop that belong only to other product types: «ISOFIX» of a stroller. A value left in such a field stays stored, but
 * names, texts, answers and searches must not use it. The default type holds the fields of all types and so proves nothing. A
 * field that stands in no other type belongs to every product.
 */
final class ForeignFields
{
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
        $all = array_replace([], ...array_values($own));

        return array_map(static fn (string $type): array => array_diff_key($all, $own[$type] ?? []), array_combine($typeIds, $typeIds));
    }
}
