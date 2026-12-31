<?php

namespace App\Services\Ai\Attributes;

/**
 * How the tables of pages name the characteristics and their values, learned from quotes that were already proven: «Гальмо:
 * ножне центральне» once read by a model teaches code to read the same line on the next page without a model. Nothing of it
 * is written by hand, so it works for any trade and language.
 */
final class SpecificationWords
{
    /** Products in which a name of a line must have meant the same characteristic. */
    private const int PRODUCTS = 2;

    /** The part of the proven quotes of a line that must agree. */
    private const float AGREED = 0.7;

    /** @var array<string, array<string, array<string, array<string, true>>>> name of a line => code => place of the number => products */
    private array $names = [];

    /** @var array<string, array<string, array<string, array<string, true>>>> code => words => value => products and sites */
    private array $values = [];

    /** @param iterable<array{product: string, field: string, value: string, url: string, quote: string}> $proven */
    public static function learn(iterable $proven): self
    {
        $words = new self;
        foreach ($proven as $one) {
            foreach (self::lines($one['quote']) as [$name, $stated]) {
                $words->names[$name][$one['field']][self::placeOf($one['value'], $stated)][$one['product']] = true;
                $words->values[$one['field']][ValueMatcher::words($stated)][$one['value']][$one['product'].' '.AttributeConsensus::site($one['url'])] = true;
            }
        }

        return $words;
    }

    /** @return list<array{string, string}> name of the line in small letters without signs, and what it states */
    public static function lines(string $text): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\s*([^:]{2,70}?)\s*:+\s*(\S.{0,159})$/u', $line, $found) === 1 && ($name = ValueMatcher::words($found[1])) !== '') {
                $lines[] = [$name, trim($found[2])];
            }
        }

        return $lines;
    }

    /** @return array<string, list<string>> code of a characteristic the line is about => places at which its number stands: only, first, last */
    public function of(string $name): array
    {
        $codes = $this->names[$name] ?? [];
        $products = array_map(static fn (array $places): int => count(array_merge(...array_values($places))), $codes);
        $all = count(array_merge(...array_values(array_map(static fn (array $places): array => array_merge(...array_values($places)), $codes)) ?: [[]]));

        return array_map(array_keys(...), array_filter($codes, static fn (string $code): bool => $products[$code] >= self::PRODUCTS && $products[$code] >= self::AGREED * $all, ARRAY_FILTER_USE_KEY));
    }

    /** The value these words were proven to mean, null when they were met once or meant different things. */
    public function meaning(string $code, string $stated): ?string
    {
        $met = array_map(count(...), $this->values[$code][ValueMatcher::words($stated)] ?? []);
        arsort($met);

        return $met !== [] && reset($met) >= self::PRODUCTS && reset($met) >= self::AGREED * array_sum($met) ? (string) array_key_first($met) : null;
    }

    /** «40-105 см» states two characteristics: which end of the range is this one. */
    private static function placeOf(string $value, string $stated): string
    {
        preg_match_all('/\d+(?:[.,]\d+)?/', $stated, $found);
        $numbers = array_map(static fn (string $number): float => (float) str_replace(',', '.', $number), $found[0]);

        return match (true) {
            ! is_numeric($value), count($numbers) < 2 => 'only',
            abs($numbers[0] - (float) $value) < 1e-9 => 'first',
            default => 'last',
        };
    }
}
