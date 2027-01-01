<?php

namespace App\Services\Sources\Records;

final class SourceRecordSnapshotSanitizer
{
    /**
     * @var list<string>
     */
    private const FORBIDDEN_KEYS = [
        'standard_price',
        'seller_ids',
        'variant_seller_ids',
        'supplier_price',
        'supplier_prices',
        'purchase_price',
        'cost',
        'cost_price',
        'margin',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sanitize(array $payload): array
    {
        $filtered = [];

        foreach ($payload as $key => $value) {
            if ($this->isForbiddenKey($key)) {
                continue;
            }

            if (is_array($value)) {
                $value = $this->sanitize($value);

                if ($value === []) {
                    continue;
                }
            }

            $filtered[$key] = $value;
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function containsForbiddenKeys(array $payload): bool
    {
        foreach ($payload as $key => $value) {
            if ($this->isForbiddenKey($key)) {
                return true;
            }

            if (is_array($value) && $this->containsForbiddenKeys($value)) {
                return true;
            }
        }

        return false;
    }

    private function isForbiddenKey(mixed $key): bool
    {
        if (! is_string($key)) {
            return false;
        }

        $normalized = mb_strtolower($key);

        foreach (self::FORBIDDEN_KEYS as $forbidden) {
            if (mb_strtolower($forbidden) === $normalized) {
                return true;
            }
        }

        return false;
    }
}
