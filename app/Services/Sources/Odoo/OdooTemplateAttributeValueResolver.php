<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;

final class OdooTemplateAttributeValueResolver
{
    public const MODEL = 'product.template.attribute.value';

    private const int READ_BATCH = 200;

    public function __construct(
        private readonly OdooJson2Client $client,
        private readonly OdooFieldAllowlist $fieldAllowlist,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $variantRows
     * @return array<int, array{attribute: string, value: string}>
     */
    public function resolveForVariantRows(
        ConnectorAccount $account,
        OdooSourceSettings $settings,
        array $variantRows,
    ): array {
        $ids = [];

        foreach ($variantRows as $row) {
            foreach ($this->ptavIdsFromRow($row) as $id) {
                $ids[$id] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $fields = $this->fieldAllowlist->allowedFieldsFor(self::MODEL, $settings->fieldMap);
        $map = [];

        foreach (array_chunk(array_keys($ids), self::READ_BATCH) as $chunk) {
            $response = $this->client->call(
                $account,
                self::MODEL,
                'read',
                [
                    'ids' => array_map(intval(...), $chunk),
                    'fields' => $fields,
                    'context' => ['active_test' => false],
                ],
                $settings->odooDatabase,
                $settings->fieldMap,
            );

            $rows = array_is_list($response) ? $response : ($response['records'] ?? []);

            if (! is_array($rows)) {
                throw new OdooClientException('Invalid attribute value read payload.');
            }

            foreach ($rows as $ptav) {
                if (! is_array($ptav) || ! isset($ptav['id']) || ! is_int($ptav['id'])) {
                    continue;
                }

                $attribute = $ptav['attribute_id'] ?? null;
                $value = $ptav['product_attribute_value_id'] ?? $ptav['name'] ?? null;

                $attrName = is_array($attribute) ? (string) ($attribute[1] ?? '') : (is_string($attribute) ? $attribute : '');
                $valueName = is_array($value) ? (string) ($value[1] ?? '') : (is_string($value) ? $value : (string) ($ptav['name'] ?? ''));

                if ($attrName === '' && $valueName === '') {
                    continue;
                }

                $map[$ptav['id']] = [
                    'attribute' => $attrName !== '' ? $attrName : 'Attribute',
                    'value' => $valueName,
                ];
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, array{attribute: string, value: string}>  $resolved
     * @return list<array{0: string, 1: string}>
     */
    public function pairsForRow(array $row, array $resolved): array
    {
        $pairs = [];

        foreach ($this->ptavIdsFromRow($row) as $id) {
            if (! isset($resolved[$id])) {
                continue;
            }

            $pairs[] = [$resolved[$id]['attribute'], $resolved[$id]['value']];
        }

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<int>
     */
    private function ptavIdsFromRow(array $row): array
    {
        $raw = $row['product_template_attribute_value_ids'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $id) {
            if (is_int($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
