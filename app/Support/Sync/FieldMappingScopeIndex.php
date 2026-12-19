<?php

namespace App\Support\Sync;

final class FieldMappingScopeIndex
{
    public static function key(string $fieldBindingId, ?int $attributeSetScope): string
    {
        $scopePart = $attributeSetScope === null ? '' : (string) $attributeSetScope;

        return $fieldBindingId.'|'.$scopePart;
    }

    /**
     * @param  array<string, mixed>  $mapping
     */
    public static function keyFromMapping(array $mapping): ?string
    {
        $bindingId = $mapping['field_binding_id'] ?? null;

        if (! is_string($bindingId) || $bindingId === '') {
            return null;
        }

        $scope = $mapping['attribute_set_scope'] ?? null;
        $scopeInt = is_int($scope) ? $scope : (is_numeric($scope) ? (int) $scope : null);

        return self::key($bindingId, $scopeInt);
    }
}
