<?php

namespace App\Support\Sync;

final class EffectiveFieldMappingResolver
{
    /**
     * @param  list<array<string, mixed>>  $mappings
     * @return list<array<string, mixed>>
     */
    public static function forAttributeSet(array $mappings, ?int $attributeSetId): array
    {
        /** @var array<string, array<string, mixed>> $globalByBinding */
        $globalByBinding = [];
        /** @var array<string, array<string, mixed>> $scopedByBinding */
        $scopedByBinding = [];

        foreach ($mappings as $mapping) {
            $bindingId = $mapping['field_binding_id'] ?? null;

            if (! is_string($bindingId) || $bindingId === '') {
                continue;
            }

            $scope = $mapping['attribute_set_scope'] ?? null;
            $scopeInt = is_int($scope) ? $scope : (is_numeric($scope) ? (int) $scope : null);
            $hasExplicitScope = array_key_exists('attribute_set_scope', $mapping);

            if ($scopeInt === null && ! $hasExplicitScope) {
                $globalByBinding[$bindingId] = $mapping;

                continue;
            }

            if ($scopeInt === null) {
                $globalByBinding[$bindingId] = $mapping;

                continue;
            }

            if ($attributeSetId !== null && $scopeInt === $attributeSetId) {
                $scopedByBinding[$bindingId] = $mapping;
            }
        }

        $effective = $globalByBinding;

        foreach ($scopedByBinding as $bindingId => $scopedMapping) {
            $effective[$bindingId] = $scopedMapping;
        }

        return array_values($effective);
    }
}
