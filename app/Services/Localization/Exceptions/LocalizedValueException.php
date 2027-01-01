<?php

namespace App\Services\Localization\Exceptions;

use RuntimeException;

/**
 * Rejection of a localized-value operation. `reason` is a stable machine-readable code.
 */
final class LocalizedValueException extends RuntimeException
{
    public const UNSUPPORTED_LOCALE = 'unsupported_locale';

    public const LOCALE_NOT_ENABLED = 'locale_not_enabled';

    public const VALUE_TOO_LONG = 'value_too_long';

    public const PROJECTION_WOULD_BE_EMPTY = 'projection_would_be_empty';

    public const WORKSPACE_MISMATCH = 'workspace_mismatch';

    public const PRODUCT_NOT_FOUND = 'product_not_found';

    public const SOURCE_TEXT_MISSING = 'source_text_missing';

    public const INVALID_SOURCE_LOCALE = 'invalid_source_locale';

    public const ACTOR_REQUIRED = 'actor_required';

    public const WORKSPACE_NOT_FOUND = 'workspace_not_found';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function unsupportedLocale(string $locale): self
    {
        return new self(self::UNSUPPORTED_LOCALE, "Content locale [{$locale}] is not in config/content_locales.php.");
    }

    public static function localeNotEnabled(string $locale, string $workspaceId): self
    {
        return new self(self::LOCALE_NOT_ENABLED, "Content locale [{$locale}] is not enabled for workspace [{$workspaceId}].");
    }

    public static function valueTooLong(string $field, int $length, int $limit): self
    {
        return new self(self::VALUE_TOO_LONG, "Value of [{$field}] is {$length} characters; the limit is {$limit}.");
    }

    public static function projectionWouldBeEmpty(string $field): self
    {
        return new self(
            self::PROJECTION_WOULD_BE_EMPTY,
            "Operation rejected: [{$field}] would have no value in any enabled content locale.",
        );
    }

    public static function workspaceMismatch(int|string $productId, string $expected, string $actual): self
    {
        return new self(
            self::WORKSPACE_MISMATCH,
            "Product [{$productId}] belongs to workspace [{$actual}], not [{$expected}].",
        );
    }

    public static function productNotFound(int|string $productId): self
    {
        return new self(self::PRODUCT_NOT_FOUND, "Product [{$productId}] was not found.");
    }

    public static function sourceTextMissing(string $field, string $sourceLocale): self
    {
        return new self(
            self::SOURCE_TEXT_MISSING,
            "Source locale [{$sourceLocale}] has no stored text for [{$field}]; the source hash cannot be taken.",
        );
    }

    public static function invalidSourceLocale(string $sourceLocale, string $locale): self
    {
        return new self(
            self::INVALID_SOURCE_LOCALE,
            "Source locale [{$sourceLocale}] is not a valid source for locale [{$locale}].",
        );
    }

    public static function actorRequired(): self
    {
        return new self(
            self::ACTOR_REQUIRED,
            'An accepted machine-generated text must name the user who confirmed it.',
        );
    }

    public static function workspaceNotFound(string $workspaceId): self
    {
        return new self(self::WORKSPACE_NOT_FOUND, "Workspace [{$workspaceId}] was not found.");
    }
}
