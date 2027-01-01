<?php

namespace App\Support\Sync;

use App\Enums\SyncConfigurationOperationalState;

final class SyncConfigurationRevisionHasher
{
    private const PREFIX = 'platform.sync-configuration-revision.v6';

    /**
     * @param  list<FieldMappingRevisionEntry|array{
     *     field_binding_id: string,
     *     external_field_key: string,
     *     option_mappings?: list<array{internal_option_key: string, external_option_value: string}>
     * }>  $fieldMappings
     */
    public function hash(
        SyncOperationSet $enabledOperations,
        SyncConfigurationOperationalState $operationalState,
        array $fieldMappings = [],
        ?ConnectorExecutionConfiguration $connectorExecutionConfiguration = null,
        ?SyncProductSelectionDescriptor $selection = null,
    ): string {
        $payload = new \stdClass;
        $payload->enabled_operations = $enabledOperations->values();
        $payload->operational_state = $operationalState->value;
        $payload->selection = ($selection ?? SyncProductSelectionDescriptor::empty())->toRevisionArray();
        $payload->connector_execution_configuration = ($connectorExecutionConfiguration ?? ConnectorExecutionConfiguration::empty())
            ->toRevisionArray();
        $payload->field_mappings = $this->canonicalizeFieldMappings($fieldMappings);

        $json = $this->encodeCanonicalJson($this->sortObjectKeysRecursively($payload));

        return hash('sha256', self::PREFIX."\n".$json);
    }

    /**
     * @param  list<FieldMappingRevisionEntry|array{
     *     field_binding_id: string,
     *     external_field_key: string,
     *     attribute_set_scope?: ?int,
     *     option_mappings?: list<array{internal_option_key: string, external_option_value: string}>
     * }>  $fieldMappings
     * @return list<array{
     *     field_binding_id: string,
     *     external_field_key: string,
     *     attribute_set_scope: ?int,
     *     option_mappings: list<array{internal_option_key: string, external_option_value: string}>
     * }>
     */
    private function canonicalizeFieldMappings(array $fieldMappings): array
    {
        $normalized = array_map(function (FieldMappingRevisionEntry|array $entry): array {
            if ($entry instanceof FieldMappingRevisionEntry) {
                return $entry->toRevisionArray();
            }

            $optionMappings = $entry['option_mappings'] ?? [];
            $scope = $entry['attribute_set_scope'] ?? null;
            $scopeInt = is_int($scope) ? $scope : (is_numeric($scope) ? (int) $scope : null);

            return [
                'field_binding_id' => $entry['field_binding_id'],
                'external_field_key' => $entry['external_field_key'],
                'attribute_set_scope' => $scopeInt,
                'option_mappings' => $this->canonicalizeOptionMappings($optionMappings),
            ];
        }, $fieldMappings);

        usort(
            $normalized,
            static function (array $left, array $right): int {
                $bindingCompare = strcmp($left['field_binding_id'], $right['field_binding_id']);

                if ($bindingCompare !== 0) {
                    return $bindingCompare;
                }

                $leftScope = $left['attribute_set_scope'];
                $rightScope = $right['attribute_set_scope'];

                if ($leftScope === null && $rightScope !== null) {
                    return -1;
                }

                if ($leftScope !== null && $rightScope === null) {
                    return 1;
                }

                if ($leftScope !== null && $rightScope !== null) {
                    $scopeCompare = $leftScope <=> $rightScope;

                    if ($scopeCompare !== 0) {
                        return $scopeCompare;
                    }
                }

                return strcmp($left['external_field_key'], $right['external_field_key']);
            },
        );

        return $normalized;
    }

    /**
     * @param  list<FieldOptionMappingRevisionEntry|array{internal_option_key: string, external_option_value: string}>  $optionMappings
     * @return list<array{internal_option_key: string, external_option_value: string}>
     */
    private function canonicalizeOptionMappings(array $optionMappings): array
    {
        $normalized = array_map(function (FieldOptionMappingRevisionEntry|array $entry): array {
            if ($entry instanceof FieldOptionMappingRevisionEntry) {
                return $entry->toRevisionArray();
            }

            return [
                'internal_option_key' => $entry['internal_option_key'],
                'external_option_value' => $entry['external_option_value'],
            ];
        }, $optionMappings);

        usort(
            $normalized,
            static fn (array $left, array $right): int => strcmp($left['internal_option_key'], $right['internal_option_key']),
        );

        return $normalized;
    }

    private function encodeCanonicalJson(mixed $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException $exception) {
            throw new \RuntimeException(
                'Sync configuration revision payload could not be encoded as canonical JSON.',
                previous: $exception,
            );
        }
    }

    private function sortObjectKeysRecursively(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $array = (array) $value;
            ksort($array, SORT_STRING);

            $result = new \stdClass;

            foreach ($array as $key => $nested) {
                $result->{$key} = $this->sortObjectKeysRecursively($nested);
            }

            return $result;
        }

        if (is_array($value)) {
            return array_map(
                fn (mixed $item): mixed => $this->sortObjectKeysRecursively($item),
                $value,
            );
        }

        return $value;
    }
}
