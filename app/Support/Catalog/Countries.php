<?php

namespace App\Support\Catalog;

use Locale;
use ResourceBundle;

/** Countries of ISO 3166-1 with names from ICU, so no list of our own has to be kept and translated. */
final class Countries
{
    /** Two letter regions of ICU that are no countries. */
    private const array NOT_COUNTRIES = ['AC', 'CP', 'CQ', 'DG', 'EA', 'EU', 'EZ', 'IC', 'QO', 'TA', 'UN', 'XA', 'XB', 'ZZ'];

    /** @return array<string, string> code => name, sorted for the language of the screen */
    public static function options(?string $locale = null): array
    {
        static $options = [];
        $locale ??= app()->getLocale();

        return $options[$locale] ??= self::read($locale);
    }

    public static function isKnown(string $code): bool
    {
        return isset(self::options()[$code]);
    }

    public static function name(?string $code, ?string $locale = null): ?string
    {
        return $code === null ? null : (self::options($locale)[$code] ?? $code);
    }

    public static function flag(string $code): string
    {
        return implode('', array_map(static fn (string $letter): string => mb_chr(0x1F1E6 + ord($letter) - ord('A')), str_split($code)));
    }

    /** @return array<string, string> */
    private static function read(string $locale): array
    {
        $names = [];
        foreach (ResourceBundle::create('en', 'ICUDATA-region')?->get('Countries') ?? [] as $code => $name) {
            if (preg_match('/^[A-Z]{2}$/', (string) $code) === 1 && ! in_array($code, self::NOT_COUNTRIES, true)) {
                $names[$code] = Locale::getDisplayRegion('und_'.$code, $locale) ?: $name;
            }
        }
        (new \Collator($locale))->asort($names);

        return $names;
    }
}
