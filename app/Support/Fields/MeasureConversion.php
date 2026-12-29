<?php

namespace App\Support\Fields;

use ResourceBundle;
use RuntimeException;

/**
 * Factors of units from the table of Unicode CLDR that ICU carries inside PHP. Compound names are taken apart by its grammar:
 * «kilometer-per-hour», «gram-per-square-meter», «milliampere-hour».
 */
final class MeasureConversion
{
    private const PREFIXES = [
        'nano' => 1e-9, 'micro' => 1e-6, 'milli' => 1e-3, 'centi' => 1e-2, 'deci' => 1e-1, 'hecto' => 1e2, 'kilo' => 1e3, 'mega' => 1e6, 'giga' => 1e9, 'tera' => 1e12,
        'kibi' => 1024, 'mebi' => 1024 ** 2, 'gibi' => 1024 ** 3, 'tebi' => 1024 ** 4,
    ];

    /** @var array<string, array{0: string, 1: string|null}>|null unit => factor, offset */
    private static ?array $units = null;

    /** @var array<string, string> */
    private static array $constants = [];

    /** @var array<string, array{0: float, 1: float}> */
    private static array $known = [];

    /** @return array{0: float, 1: float} factor and offset to the base of the measure */
    public static function of(string $name): array
    {
        return self::$known[$name] ??= self::read($name);
    }

    /** @return array{0: float, 1: float} */
    private static function read(string $name): array
    {
        self::load();
        if (isset(self::$units[$name])) {
            [$factor, $offset] = self::$units[$name];

            return [self::evaluate($factor), $offset === null ? 0.0 : self::evaluate($offset)];
        }
        $result = 1.0;
        foreach (explode('-per-', $name) as $place => $side) {
            $factor = self::product($side);
            $result = $place === 0 ? $factor : $result / $factor;
        }

        return [$result, 0.0];
    }

    private static function product(string $side): float
    {
        $words = explode('-', $side);
        $result = 1.0;
        $power = 1;
        while ($words !== []) {
            if (in_array($words[0], ['square', 'cubic'], true)) {
                $power = array_shift($words) === 'square' ? 2 : 3;

                continue;
            }
            // The longest known name first: «pound-force», not «pound».
            for ($length = count($words); $length > 0; $length--) {
                $factor = self::single(implode('-', array_slice($words, 0, $length)));
                if ($factor !== null) {
                    $result *= $factor ** $power;
                    $words = array_slice($words, $length);
                    $power = 1;

                    continue 2;
                }
            }

            throw new RuntimeException("CLDR has no conversion for [{$side}].");
        }

        return $result;
    }

    private static function single(string $unit): ?float
    {
        if (isset(self::$units[$unit])) {
            return self::evaluate(self::$units[$unit][0]);
        }
        foreach (self::PREFIXES as $prefix => $times) {
            $rest = substr($unit, strlen($prefix));
            if (str_starts_with($unit, $prefix) && isset(self::$units[$rest])) {
                return $times * self::evaluate(self::$units[$rest][0]);
            }
        }

        return null;
    }

    /** «a*b/c*d» of CLDR means (a*b)/(c*d). */
    private static function evaluate(string $expression): float
    {
        $sides = array_map(static fn (string $side): float => array_product(array_map(
            static fn (string $part): float => is_numeric($part = trim($part)) ? (float) $part : self::evaluate(self::$constants[$part]
                ?? throw new RuntimeException("CLDR has no constant [{$part}].")),
            explode('*', $side),
        )), explode('/', $expression));

        return $sides[0] / ($sides[1] ?? 1.0);
    }

    private static function load(): void
    {
        if (self::$units !== null) {
            return;
        }
        $bundle = ResourceBundle::create('units', null, false);
        $units = $bundle?->get('convertUnits');
        if ($units === null) {
            throw new RuntimeException('ICU of PHP has no table of units. ICU 68 or newer is needed.');
        }
        foreach ($bundle->get('unitConstants') as $name => $value) {
            self::$constants[$name] = $value;
        }
        self::$units = [];
        foreach ($units as $name => $row) {
            if ($row->get('factor') !== null) {
                self::$units[$name] = [$row->get('factor'), $row->get('offset')];
            }
        }
    }
}
