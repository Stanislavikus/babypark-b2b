<?php

namespace App\Support\Fields;

/** What a person has changed in an open form, and what somebody else has saved meanwhile. One rule for every form that saves a value of a field. */
final class OpenForm
{
    /**
     * @param  array<string, mixed>  $typed  what is on the screen
     * @param  array<string, mixed>  $seen  what the form has shown
     * @return array<string, mixed>
     */
    public static function changes(array $typed, array $seen): array
    {
        return array_filter(array_intersect_key($typed, $seen), static fn (mixed $value, string $name): bool => ! self::isSame($value, $seen[$name]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Values that both have changed, as they are saved now. The caller holds the lock under which $now was read.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $seen
     * @param  array<string, mixed>  $now
     * @return array<string, mixed>
     */
    public static function conflicts(array $changes, array $seen, array $now): array
    {
        return array_filter(array_intersect_key($now, $changes), static fn (mixed $value, string $name): bool => ! self::isSame($value, $seen[$name]) && ! self::isSame($value, $changes[$name]), ARRAY_FILTER_USE_BOTH);
    }

    /** A form gives «0» for 0 and an empty text for nothing. */
    private static function isSame(mixed $one, mixed $other): bool
    {
        $plain = static fn (mixed $value): mixed => match (true) {
            $value === '', $value === [] => null,
            is_numeric($value) => (float) $value,
            default => $value,
        };

        return $plain($one) === $plain($other);
    }
}
