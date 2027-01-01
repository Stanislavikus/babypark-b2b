<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Records\SourceRecordInput;

final class OdooProductRecordMapper
{
    public function __construct(
        private readonly OdooValueNormalizer $normalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $fieldMap
     * @param  list<string>  $hashExclude
     */
    public function mapTemplate(
        array $row,
        array $fieldMap,
        array $hashExclude,
        ?SourceRecordIntakeState $intakeState,
    ): SourceRecordInput {
        $variantCount = (int) ($row['product_variant_count'] ?? 1);
        $sku = $variantCount > 1 ? null : $this->normalizer->odooString($row['default_code'] ?? null);

        return $this->mapRecord(
            externalModel: 'product.template',
            row: $row,
            parentExternalId: null,
            sku: $sku,
            fieldMap: $fieldMap,
            hashExclude: $hashExclude,
            intakeState: $intakeState,
            variantCount: $variantCount,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $fieldMap
     * @param  list<string>  $hashExclude
     */
    /**
     * @param  list<array{0: string, 1: string}>  $variantAttributePairs
     */
    public function mapVariant(
        array $row,
        array $fieldMap,
        array $hashExclude,
        ?SourceRecordIntakeState $intakeState,
        array $variantAttributePairs = [],
    ): SourceRecordInput {
        $template = $row['product_tmpl_id'] ?? null;
        $parentId = null;

        if (is_array($template)) {
            $parentId = isset($template[0]) ? (string) $template[0] : null;
        } elseif (is_int($template)) {
            $parentId = (string) $template;
        }

        return $this->mapRecord(
            externalModel: 'product.product',
            row: $row,
            parentExternalId: $parentId,
            sku: $this->normalizer->odooString($row['default_code'] ?? null),
            fieldMap: $fieldMap,
            hashExclude: $hashExclude,
            intakeState: $intakeState,
            variantCount: null,
            variantAttributes: $variantAttributePairs,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $fieldMap
     * @param  list<string>  $hashExclude
     * @param  list<array{0: string, 1: string}>|null  $variantAttributes
     */
    private function mapRecord(
        string $externalModel,
        array $row,
        ?string $parentExternalId,
        ?string $sku,
        array $fieldMap,
        array $hashExclude,
        ?SourceRecordIntakeState $intakeState,
        ?int $variantCount = null,
        ?array $variantAttributes = null,
    ): SourceRecordInput {
        $id = $row['id'] ?? null;

        if (! is_int($id)) {
            throw new OdooProtocolException('Record id is required.');
        }

        $updatedAt = $this->normalizer->parseWriteDateUtc($row['write_date'] ?? null);
        $createDate = $this->normalizer->parseWriteDateUtc($row['create_date'] ?? $row['write_date'] ?? null);

        $remoteDefaultCode = $this->normalizer->odooString($row['default_code'] ?? null);

        $significant = [
            'name' => $this->normalizer->odooString($row['name'] ?? null),
            'odoo_default_code' => $remoteDefaultCode,
            'categ_id' => $this->normalizer->many2one($row['categ_id'] ?? null),
            'weight' => $this->normalizer->odooScalar($row['weight'] ?? null),
            'volume' => $this->normalizer->odooScalar($row['volume'] ?? null),
            'uom_id' => $this->normalizer->many2one($row['uom_id'] ?? null),
            'type' => $this->normalizer->odooString($row['type'] ?? null),
            'list_price' => $this->normalizer->odooScalar($row['list_price'] ?? null),
        ];

        if ($variantCount !== null) {
            $significant['variant_count'] = $variantCount;
        }

        if ($variantAttributes !== null) {
            $significant['variant_attributes'] = $variantAttributes;
        }

        foreach ($fieldMap as $canonical => $odooField) {
            if ($canonical === 'brand') {
                $m2o = $this->normalizer->many2one($row[$odooField] ?? null);
                $significant['brand'] = $m2o['name'] ?? null;
                $significant['brand_odoo_id'] = $m2o['id'] ?? null;

                continue;
            }

            if (in_array($canonical, ['prep_state', 'origin_supplier_name', 'origin_supplier_code', 'origin_barcode'], true)) {
                $significant[$canonical] = $this->normalizer->odooString($row[$odooField] ?? null);

                continue;
            }

            $significant[$canonical] = $this->normalizer->odooScalar($row[$odooField] ?? null);
        }

        $snapshot = [
            ...$significant,
            'create_date' => $createDate->format('Y-m-d H:i:s'),
            'barcode' => $this->normalizer->odooString($row['barcode'] ?? null),
            'active' => (bool) ($row['active'] ?? true),
        ];

        return SourceRecordInput::make(
            externalModel: $externalModel,
            externalId: (string) $id,
            externalUid: null,
            parentExternalId: $parentExternalId,
            sku: $sku,
            barcode: $this->normalizer->odooString($row['barcode'] ?? null),
            active: (bool) ($row['active'] ?? true),
            updatedAt: $updatedAt,
            significantFields: $significant,
            snapshot: $snapshot,
            hashExcludeKeys: $hashExclude,
            intakeStateOnCreate: $intakeState,
        );
    }
}
