<?php

namespace App\Services\Ai\BuyerVoice;

/** Countries the search can ask, with the language of their buyers. No brand and no shop is named here. */
final class VoiceMarket
{
    /**
     * Location code of the search service, language, and prefixes of barcodes given out in the country (gs1.org/standards/id-keys/company-prefix).
     * A prefix tells where the code was registered, not where the product is made or sold, so it is only a hint.
     */
    private const MARKETS = [
        'UA' => [2804, 'uk', [[482, 482]]],
        'PL' => [2616, 'pl', [[590, 590]]],
        'DE' => [2276, 'de', [[400, 440]]],
        'IT' => [2380, 'it', [[800, 839]]],
        'FR' => [2250, 'fr', [[300, 379]]],
        'ES' => [2724, 'es', [[840, 849]]],
        'NL' => [2528, 'nl', [[870, 879]]],
        'AT' => [2040, 'de', [[900, 919]]],
        'CZ' => [2203, 'cs', [[859, 859]]],
        'SK' => [2703, 'sk', [[858, 858]]],
        'RO' => [2642, 'ro', [[594, 594]]],
        'HU' => [2348, 'hu', [[599, 599]]],
        'SE' => [2752, 'sv', [[730, 739]]],
        'DK' => [2208, 'da', [[570, 579]]],
        'PT' => [2620, 'pt', [[560, 560]]],
        'GB' => [2826, 'en', [[500, 509]]],
        'US' => [2840, 'en', [[0, 19], [30, 39], [60, 139]]],
    ];

    public static function isKnown(string $country): bool
    {
        return isset(self::MARKETS[$country]);
    }

    public static function location(string $country): int
    {
        return self::MARKETS[$country][0];
    }

    public static function language(string $country): string
    {
        return self::MARKETS[$country][1];
    }

    public static function ofBarcode(?string $barcode): ?string
    {
        if ($barcode === null || strlen($barcode) !== 13) {
            return null;
        }
        $prefix = (int) substr($barcode, 0, 3);

        return array_find_key(self::MARKETS, static fn (array $market): bool => array_any(
            $market[2],
            static fn (array $range): bool => $prefix >= $range[0] && $prefix <= $range[1],
        ));
    }

    /** The code as 13 digits, null when it is no worldwide barcode: an own number of a shop or a mistyped one. */
    public static function barcode(string $code): ?string
    {
        $code = (string) preg_replace('/[\s-]+/', '', $code);
        if (preg_match('/^\d{12,13}$/', $code) !== 1) {
            return null;
        }
        $code = str_pad($code, 13, '0', STR_PAD_LEFT);
        // 02, 04 and 2 are given out inside a shop.
        if (preg_match('/^(02|04|2)/', $code) === 1) {
            return null;
        }
        $sum = 0;
        foreach (str_split(substr($code, 0, 12)) as $place => $digit) {
            $sum += (int) $digit * ($place % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10 === (int) $code[12] ? $code : null;
    }
}
