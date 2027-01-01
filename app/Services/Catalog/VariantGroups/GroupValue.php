<?php

namespace App\Services\Catalog\VariantGroups;

use App\Enums\VariantGroupTrust;

/** One characteristic of a product with the place it was read from. */
final readonly class GroupValue
{
    /**
     * @param  string  $key  the same for the same value, however it is written
     * @param  string|null  $other  what the other place says, when it says something else
     */
    public function __construct(
        public string $text,
        public string $key,
        public VariantGroupTrust $from = VariantGroupTrust::Card,
        public ?string $other = null,
    ) {}

    /** Compares numbers and words, not spelling: «160 × 90 см» and «160x90 см» are equal. */
    public static function of(?string $text, VariantGroupTrust $from = VariantGroupTrust::Card, ?string $key = null): ?self
    {
        $text = trim((string) $text);

        return $text === '' ? null : new self($text, $key ?? self::key($text), $from);
    }

    public static function key(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['×' => 'x', 'х' => 'x', 'ё' => 'е', ',' => '.']);
        $text = (string) preg_replace('/[^\p{L}\p{N}.\/+]+/u', '', $text);

        return $text === '' ? 'none' : $text;
    }

    /** Uses the place the shop trusts and keeps the disagreement. */
    public static function choose(?self $card, ?self $name, VariantGroupTrust $trust): ?self
    {
        if ($card === null || $name === null) {
            return $card ?? $name;
        }
        [$used, $other] = $trust === VariantGroupTrust::Card ? [$card, $name] : [$name, $card];

        return $used->key === $other->key
            ? new self($used->text, $used->key)
            : new self($used->text, $used->key, $used->from, $other->text);
    }
}
