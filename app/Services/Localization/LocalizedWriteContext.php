<?php

namespace App\Services\Localization;

use App\Enums\LocalizedValueOrigin;

/**
 * Process-local switches for the Product localized-content sync.
 *
 * - suppress(): the writer (ProductLocalizedValueWriter) saves the translation object and the
 *   projection together; while it runs, the legacy-column observer must not re-process that save.
 * - withOrigin(): a legacy write (`$product->name = '…'; $product->save()`) is recorded with
 *   origin `manual` unless the calling code states otherwise, e.g. an import wraps its saves in
 *   `LocalizedWriteContext::withOrigin(LocalizedValueOrigin::Import, fn () => …)`.
 *
 * State is restored in `finally`, so an exception never leaves a switch on.
 */
final class LocalizedWriteContext
{
    private static int $suppressDepth = 0;

    /** @var list<LocalizedValueOrigin> */
    private static array $origins = [];

    public static function isSuppressed(): bool
    {
        return self::$suppressDepth > 0;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function suppress(callable $callback): mixed
    {
        self::$suppressDepth++;

        try {
            return $callback();
        } finally {
            self::$suppressDepth--;
        }
    }

    public static function currentOrigin(): LocalizedValueOrigin
    {
        return self::$origins === [] ? LocalizedValueOrigin::Manual : self::$origins[array_key_last(self::$origins)];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withOrigin(LocalizedValueOrigin $origin, callable $callback): mixed
    {
        self::$origins[] = $origin;

        try {
            return $callback();
        } finally {
            array_pop(self::$origins);
        }
    }
}
