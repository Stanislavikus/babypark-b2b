<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * JSON object of `<locale> => text` (products.<field>_translations).
 *
 * - NULL / malformed JSON read as an empty map;
 * - an empty map is stored as the JSON object `{}`, never as `[]` or NULL.
 *
 * Content rules (allowed locale keys, non-empty strings, projection) are enforced by
 * App\Services\Localization\ProductLocalizedValueWriter, not by the cast.
 *
 * @implements CastsAttributes<array<string, string>, array<string, string>|null>
 */
final class LocalizedTextMap implements CastsAttributes
{
    /** @return array<string, string> */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        $map = is_array($value) ? $value : [];

        return json_encode($map === [] ? new stdClass : $map, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
