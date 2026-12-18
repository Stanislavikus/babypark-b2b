<?php

namespace App\Services\Sources\Records;

final class SourceRecordHasher
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $excludeKeys
     */
    public function hash(array $payload, array $excludeKeys = []): string
    {
        $normalized = $this->normalize($this->withoutExcludedKeys($payload, $excludeKeys));

        $json = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $json);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $excludeKeys
     * @return array<string, mixed>
     */
    private function withoutExcludedKeys(array $payload, array $excludeKeys): array
    {
        if ($excludeKeys === []) {
            return $payload;
        }

        $exclude = array_fill_keys($excludeKeys, true);
        $filtered = [];

        foreach ($payload as $key => $value) {
            if (isset($exclude[$key])) {
                continue;
            }

            $filtered[$key] = is_array($value)
                ? $this->withoutExcludedKeys($value, $excludeKeys)
                : $value;
        }

        return $filtered;
    }

    private function normalize(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return $this->normalizeNumber($value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }

        if (! is_array($value)) {
            return $value;
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[(string) $key] = $this->normalize($item);
        }

        ksort($normalized);

        return $normalized;
    }

    private function normalizeNumber(int|float $value): string
    {
        if (is_float($value) && fmod($value, 1.0) === 0.0) {
            return (string) (int) $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        $formatted = rtrim(rtrim(sprintf('%.14F', $value), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }
}
