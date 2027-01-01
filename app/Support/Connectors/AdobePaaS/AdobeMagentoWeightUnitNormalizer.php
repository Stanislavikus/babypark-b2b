<?php

namespace App\Support\Connectors\AdobePaaS;

final class AdobeMagentoWeightUnitNormalizer
{
    public static function normalizeAdobeStoreUnit(string $weightUnit): ?string
    {
        $normalized = strtolower(trim($weightUnit));

        return match ($normalized) {
            'kgs', 'kg', 'kilogram', 'kilograms' => AdobeProductPlatformMassUnit::KILOGRAM,
            'lbs', 'lb', 'pound', 'pounds' => 'lb',
            default => null,
        };
    }

    public static function platformUnitMatchesStoreUnit(string $platformUnit, string $adobeStoreWeightUnit): bool
    {
        $adobeNormalized = self::normalizeAdobeStoreUnit($adobeStoreWeightUnit);

        if ($adobeNormalized === null) {
            return false;
        }

        return strtolower(trim($platformUnit)) === $adobeNormalized;
    }
}
