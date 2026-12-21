<?php

namespace App\Services\Sources\Odoo;

use App\Models\SourceRecord;
use InvalidArgumentException;

final readonly class OdooReadScope
{
    private const int MAX_ODOO_IDS = 1000;

    private const array ALLOWED_KEYS = [
        'only_with_prep_state',
        'odoo_ids',
        'max_templates',
    ];

    /**
     * @param  list<int>  $odooIds
     */
    public function __construct(
        public bool $onlyWithPrepState = false,
        public array $odooIds = [],
        public ?int $maxTemplates = null,
        private ?string $prepStateOdooField = null,
    ) {}

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $fieldMap
     */
    public static function fromDataSourceSettings(array $settings, array $fieldMap): self
    {
        $raw = $settings['read_scope'] ?? null;

        if ($raw === null) {
            self::validatePrepStateRequirement(false, $fieldMap);

            return new self;
        }

        if (! is_array($raw)) {
            throw new InvalidArgumentException('read_scope must be an object.');
        }

        foreach (array_keys($raw) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_KEYS, true)) {
                throw new InvalidArgumentException(sprintf('Unknown read_scope key "%s".', (string) $key));
            }
        }

        $onlyWithPrepState = (bool) ($raw['only_with_prep_state'] ?? false);

        $odooIds = $raw['odoo_ids'] ?? [];
        if ($odooIds === null) {
            $odooIds = [];
        }

        if (! is_array($odooIds)) {
            throw new InvalidArgumentException('read_scope.odoo_ids must be a list of integers.');
        }

        if (count($odooIds) > self::MAX_ODOO_IDS) {
            throw new InvalidArgumentException(sprintf('read_scope.odoo_ids may contain at most %d ids.', self::MAX_ODOO_IDS));
        }

        $normalizedIds = [];
        foreach ($odooIds as $id) {
            if (! is_int($id)) {
                throw new InvalidArgumentException('read_scope.odoo_ids entries must be integers.');
            }

            $normalizedIds[] = $id;
        }

        $normalizedIds = array_values(array_unique($normalizedIds));

        $maxTemplates = $raw['max_templates'] ?? null;
        if ($maxTemplates !== null) {
            if (! is_int($maxTemplates) || $maxTemplates < 1) {
                throw new InvalidArgumentException('read_scope.max_templates must be an integer >= 1 or null.');
            }
        }

        self::validatePrepStateRequirement($onlyWithPrepState, $fieldMap);

        $prepField = $onlyWithPrepState ? ($fieldMap['prep_state'] ?? null) : null;
        if ($onlyWithPrepState && (! is_string($prepField) || $prepField === '')) {
            throw new InvalidArgumentException('read_scope.only_with_prep_state requires field_map.prep_state.');
        }

        $scope = new self(
            onlyWithPrepState: $onlyWithPrepState,
            odooIds: $normalizedIds,
            maxTemplates: $maxTemplates,
            prepStateOdooField: is_string($prepField) ? $prepField : null,
        );

        $allowlist = new OdooFieldAllowlist;
        foreach ($scope->scopeDomainFieldNames(false) as $fieldName) {
            if ($allowlist->isForbiddenFieldName($fieldName)) {
                throw new InvalidArgumentException(sprintf('read_scope domain field "%s" is forbidden.', $fieldName));
            }
        }

        foreach ($scope->scopeDomainFieldNames(true) as $fieldName) {
            if ($allowlist->isForbiddenFieldName($fieldName)) {
                throw new InvalidArgumentException(sprintf('read_scope domain field "%s" is forbidden.', $fieldName));
            }
        }

        return $scope;
    }

    /**
     * @param  array<string, string>  $fieldMap
     */
    public static function assertReadScopeValid(?array $readScope, array $fieldMap): void
    {
        $settings = $readScope === null ? [] : ['read_scope' => $readScope];
        self::fromDataSourceSettings($settings, $fieldMap);
    }

    /**
     * @param  array<int, mixed>  $paginationDomain
     * @return array<int, mixed>
     */
    public function mergeWithPaginationDomain(array $paginationDomain, bool $variantScope): array
    {
        $scopeDomain = $this->buildScopeDomain($variantScope);

        if ($scopeDomain === []) {
            return $paginationDomain;
        }

        if ($paginationDomain === []) {
            return $scopeDomain;
        }

        return $this->combineAnd([$scopeDomain, $paginationDomain]);
    }

    /**
     * @return array<int, mixed>
     */
    public function buildReconcileListingDomain(int $lastId, bool $variantScope): array
    {
        $pagination = [['id', '>', $lastId]];

        return $this->mergeWithPaginationDomain($pagination, $variantScope);
    }

    public function isEligibleForMissingDetection(SourceRecord $record): bool
    {
        if ($this->odooIds !== []) {
            $allowed = array_fill_keys($this->odooIds, true);

            if ($record->external_model === OdooProductReader::SCOPE_TEMPLATE) {
                $id = (int) $record->external_id;
                if (! isset($allowed[$id])) {
                    return false;
                }
            } elseif ($record->external_model === OdooProductReader::SCOPE_VARIANT) {
                $parent = $record->parent_external_id;
                if ($parent === null || $parent === '') {
                    return false;
                }

                if (! isset($allowed[(int) $parent])) {
                    return false;
                }
            }
        }

        if ($this->onlyWithPrepState) {
            $snapshot = is_array($record->source_snapshot) ? $record->source_snapshot : [];
            $prep = $snapshot['prep_state'] ?? null;

            if (! is_string($prep) || $prep === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function scopeDomainFieldNames(bool $variantScope): array
    {
        $names = [];

        if ($this->onlyWithPrepState && $this->prepStateOdooField !== null) {
            $names[] = $variantScope
                ? 'product_tmpl_id.'.$this->prepStateOdooField
                : $this->prepStateOdooField;
        }

        if ($this->odooIds !== []) {
            $names[] = $variantScope ? 'product_tmpl_id' : 'id';
        }

        return $names;
    }

    /**
     * @return array<int, mixed>
     */
    private function buildScopeDomain(bool $variantScope): array
    {
        $parts = [];

        if ($this->onlyWithPrepState && $this->prepStateOdooField !== null) {
            $field = $variantScope
                ? 'product_tmpl_id.'.$this->prepStateOdooField
                : $this->prepStateOdooField;

            $parts[] = [$field, '!=', false];
        }

        if ($this->odooIds !== []) {
            $parts[] = $variantScope
                ? ['product_tmpl_id', 'in', $this->odooIds]
                : ['id', 'in', $this->odooIds];
        }

        return $this->combineAnd($parts);
    }

    /**
     * @param  list<array<int, mixed>>  $parts
     * @return array<int, mixed>
     */
    private function combineAnd(array $parts): array
    {
        $parts = array_values(array_filter($parts, fn ($part): bool => $part !== []));

        if ($parts === []) {
            return [];
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        $domain = array_shift($parts);
        foreach ($parts as $part) {
            $domain = ['&', $domain, $part];
        }

        return $domain;
    }

    /**
     * @param  array<string, string>  $fieldMap
     */
    private static function validatePrepStateRequirement(bool $onlyWithPrepState, array $fieldMap): void
    {
        if ($onlyWithPrepState && ! isset($fieldMap['prep_state'])) {
            throw new InvalidArgumentException('read_scope.only_with_prep_state requires field_map.prep_state.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toSettingsArray(): array
    {
        $payload = [];

        if ($this->onlyWithPrepState) {
            $payload['only_with_prep_state'] = true;
        }

        if ($this->odooIds !== []) {
            $payload['odoo_ids'] = $this->odooIds;
        }

        if ($this->maxTemplates !== null) {
            $payload['max_templates'] = $this->maxTemplates;
        }

        return $payload;
    }
}
