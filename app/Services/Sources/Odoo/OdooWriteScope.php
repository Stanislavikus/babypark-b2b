<?php

namespace App\Services\Sources\Odoo;

use InvalidArgumentException;

final readonly class OdooWriteScope
{
    /**
     * @param  list<int>  $odooIds
     */
    public function __construct(
        public array $odooIds,
        public int $maxPerAction,
    ) {}

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function fromDataSourceSettings(array $settings): self
    {
        $raw = $settings['write_scope'] ?? null;

        if (! is_array($raw)) {
            return new self([], 20);
        }

        $ids = $raw['odoo_ids'] ?? [];
        if (! is_array($ids)) {
            $ids = [];
        }

        $normalizedIds = array_values(array_unique(array_filter(array_map(
            static fn ($id): ?int => is_int($id) ? $id : (is_numeric($id) ? (int) $id : null),
            $ids,
        ))));

        $max = $raw['max_per_action'] ?? 20;
        $maxPerAction = is_int($max) ? max(1, min(20, $max)) : 20;

        return new self($normalizedIds, $maxPerAction);
    }

    public function allowsId(int $odooTemplateId): bool
    {
        if ($this->odooIds === []) {
            return false;
        }

        return in_array($odooTemplateId, $this->odooIds, true);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function assertValid(array $scope, array $settings = []): array
    {
        if (! isset($scope['odoo_ids']) || ! is_array($scope['odoo_ids'])) {
            throw new InvalidArgumentException('write_scope.odoo_ids must be an array.');
        }

        $ids = [];
        foreach ($scope['odoo_ids'] as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                throw new InvalidArgumentException('write_scope.odoo_ids must contain integers.');
            }
            $ids[] = (int) $id;
        }

        $payload = [
            'odoo_ids' => array_values(array_unique($ids)),
        ];

        if (isset($scope['max_per_action'])) {
            if (! is_int($scope['max_per_action'])) {
                throw new InvalidArgumentException('write_scope.max_per_action must be an integer.');
            }
            $payload['max_per_action'] = max(1, min(20, $scope['max_per_action']));
        }

        return $payload;
    }
}
