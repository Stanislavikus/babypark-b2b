<?php

namespace App\Services\Sources\Odoo;

use InvalidArgumentException;

final class OdooFieldAllowlist
{
    /**
     * @var list<string>
     */
    private const ALLOWED_METHODS = ['search_read', 'read', 'search', 'search_count'];

    /**
     * @var array<string, list<string>>
     */
    private const CORE_FIELDS = [
        'product.template' => [
            'id',
            'name',
            'default_code',
            'barcode',
            'active',
            'write_date',
            'create_date',
            'categ_id',
            'weight',
            'volume',
            'uom_id',
            'type',
            'list_price',
            'product_variant_count',
        ],
        'product.product' => [
            'id',
            'name',
            'default_code',
            'barcode',
            'active',
            'write_date',
            'create_date',
            'product_tmpl_id',
            'product_template_attribute_value_ids',
            'display_name',
        ],
        'product.category' => [
            'id',
            'name',
            'parent_id',
            'complete_name',
            'write_date',
        ],
        'product.template.attribute.value' => [
            'id',
            'name',
            'attribute_id',
            'product_attribute_value_id',
            'write_date',
        ],
    ];

    /**
     * @var list<string>
     */
    private const FIELD_MAP_PRODUCT_MODELS = [
        'product.template',
        'product.product',
    ];

    /**
     * @var list<string>
     */
    private const FIELD_MAP_CANONICAL = [
        'brand',
        'prep_state',
        'origin_supplier_name',
        'origin_supplier_code',
        'origin_barcode',
        'length',
        'width',
        'height',
        'name_en',
        'name_de',
        'seo_name_uk',
        'seo_name_ru',
        'seo_name_en',
        'seo_name_de',
    ];

    private const FORBIDDEN_SUPPLIER_FIELD_EXCEPTIONS = [
        'bp_origin_supplier_name',
        'bp_origin_supplier_code',
    ];

    public function assertMethodAllowed(string $method): void
    {
        if (! in_array($method, self::ALLOWED_METHODS, true)) {
            throw new InvalidArgumentException(sprintf('Odoo method "%s" is not allowed.', $method));
        }
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, string>  $fieldMap
     */
    public function assertFieldsAllowed(string $model, array $fields, array $fieldMap = []): void
    {
        $allowed = array_fill_keys($this->allowedFieldsFor($model, $fieldMap), true);

        foreach ($fields as $field) {
            if (! is_string($field) || $field === '') {
                throw new InvalidArgumentException('Odoo field names must be non-empty strings.');
            }

            if ($this->isForbiddenFieldName($field)) {
                throw new InvalidArgumentException(sprintf('Odoo field "%s" is forbidden.', $field));
            }

            if (! isset($allowed[$field])) {
                throw new InvalidArgumentException(sprintf('Odoo field "%s" is not on the allowlist for %s.', $field, $model));
            }
        }
    }

    /**
     * @param  array<string, string>  $fieldMap
     * @return list<string>
     */
    public function allowedFieldsFor(string $model, array $fieldMap): array
    {
        $core = self::CORE_FIELDS[$model] ?? throw new InvalidArgumentException(sprintf('Unknown Odoo model "%s".', $model));

        if (! in_array($model, self::FIELD_MAP_PRODUCT_MODELS, true)) {
            return array_values(array_unique($core));
        }

        $extra = [];
        foreach ($fieldMap as $canonical => $odooField) {
            if (! is_string($canonical) || ! is_string($odooField) || $odooField === '') {
                continue;
            }

            if (! in_array($canonical, self::FIELD_MAP_CANONICAL, true)) {
                continue;
            }

            if ($this->isForbiddenFieldName($odooField)) {
                throw new InvalidArgumentException(sprintf('Mapped Odoo field "%s" is forbidden.', $odooField));
            }

            $extra[] = $odooField;
        }

        return array_values(array_unique([...$core, ...$extra]));
    }

    public function assertFieldMapValid(array $fieldMap): void
    {
        if ($fieldMap === []) {
            return;
        }

        foreach ($fieldMap as $canonical => $odooField) {
            if (! is_string($canonical) || ! is_string($odooField) || $odooField === '') {
                throw new InvalidArgumentException('field_map entries must be canonical key to non-empty Odoo field name.');
            }

            if (! in_array($canonical, self::FIELD_MAP_CANONICAL, true)) {
                throw new InvalidArgumentException(sprintf('Unknown canonical field_map key "%s".', $canonical));
            }

            if ($this->isForbiddenFieldName($odooField)) {
                throw new InvalidArgumentException(sprintf('Mapped Odoo field "%s" is forbidden.', $odooField));
            }
        }
    }

    public function isForbiddenFieldName(string $fieldName): bool
    {
        $normalized = mb_strtolower($fieldName);

        foreach (self::FORBIDDEN_SUPPLIER_FIELD_EXCEPTIONS as $allowed) {
            if ($normalized === mb_strtolower($allowed)) {
                return false;
            }
        }

        $blocked = ['standard_price', 'seller_ids', 'product.supplierinfo'];

        foreach ($blocked as $exact) {
            if ($normalized === mb_strtolower($exact)) {
                return true;
            }
        }

        foreach (['cost', 'margin', 'standard_price', 'seller', 'supplier', 'pricelist'] as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
