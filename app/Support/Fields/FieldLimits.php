<?php

namespace App\Support\Fields;

/**
 * Single source of truth for master product field length limits (F-1).
 */
final class FieldLimits
{
    public const CODE_NAME = 'name';

    public const CODE_SKU = 'sku';

    public const CODE_BARCODE_EAN = 'barcode_ean';

    public const CODE_DESCRIPTION = 'description';

    public const CODE_META_TITLE = 'meta_title';

    public const CODE_META_DESCRIPTION = 'meta_description';

    public const CODE_BUYER_SUMMARY = 'buyer_summary';

    public const CODE_FAQ = 'faq';

    public const CODE_MERCHANT_TYPE = 'merchant_type';

    public const CODE_PACKAGE_TYPE = 'package_type';

    public const CODE_LIBRARY_TEXT = 'library_text';

    public const CODE_LIBRARY_LONG_TEXT = 'library_long_text';

    /** @var array<string, array{soft: ?int, hard: ?int}> */
    private const LIMITS = [
        self::CODE_NAME => ['soft' => 70, 'hard' => 255],
        self::CODE_SKU => ['soft' => 64, 'hard' => 255],
        self::CODE_BARCODE_EAN => ['soft' => null, 'hard' => 14],
        self::CODE_DESCRIPTION => ['soft' => null, 'hard' => null],
        self::CODE_META_TITLE => ['soft' => 60, 'hard' => 70],
        self::CODE_META_DESCRIPTION => ['soft' => 160, 'hard' => 255],
        self::CODE_BUYER_SUMMARY => ['soft' => null, 'hard' => null],
        self::CODE_FAQ => ['soft' => null, 'hard' => null],
        self::CODE_MERCHANT_TYPE => ['soft' => null, 'hard' => 255],
        self::CODE_PACKAGE_TYPE => ['soft' => null, 'hard' => 255],
        self::CODE_LIBRARY_TEXT => ['soft' => null, 'hard' => 255],
        self::CODE_LIBRARY_LONG_TEXT => ['soft' => null, 'hard' => 65_535],
    ];

    public static function soft(string $code): ?int
    {
        return self::LIMITS[$code]['soft'] ?? null;
    }

    public static function hard(string $code): ?int
    {
        return self::LIMITS[$code]['hard'] ?? null;
    }

    /** @return array{soft: ?int, hard: ?int} */
    public static function for(string $code): array
    {
        if (! array_key_exists($code, self::LIMITS)) {
            throw new \InvalidArgumentException("Unknown field limit code [{$code}].");
        }

        return self::LIMITS[$code];
    }

    public static function libraryTextHard(?int $definitionMaxLength): int
    {
        if ($definitionMaxLength !== null && $definitionMaxLength > 0) {
            return $definitionMaxLength;
        }

        return (int) self::hard(self::CODE_LIBRARY_TEXT);
    }

    public static function libraryLongTextHard(?int $definitionMaxLength): int
    {
        if ($definitionMaxLength !== null && $definitionMaxLength > 0) {
            return $definitionMaxLength;
        }

        return (int) self::hard(self::CODE_LIBRARY_LONG_TEXT);
    }
}
