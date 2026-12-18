<?php

namespace App\Services\Sources\Records;

final class SourceRecordSnapshotSanitizer
{
    /**
     * @var list<string>
     */
    private const FORBIDDEN_KEYS = [
        'standard_price',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sanitize(array $payload): array
    {
        $filtered = [];

        foreach ($payload as $key => $value) {
            if (in_array($key, self::FORBIDDEN_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $value = $this->sanitize($value);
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
            if (in_array($key, self::FORBIDDEN_KEYS, true)) {
                return true;
            }

            if (is_array($value) && $this->containsForbiddenKeys($value)) {
                return true;
            }
        }

        return false;
    }
}
