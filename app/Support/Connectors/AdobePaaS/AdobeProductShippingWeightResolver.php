<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Support\Sync\Preview\MappedFieldValue;
use App\Support\Sync\Preview\ProductExecutionAggregate;

final class AdobeProductShippingWeightResolver
{
    /** The attribute of Magento filled by `product.weight` and by nothing else. */
    public const string EXTERNAL_KEY = 'weight';

    /** Fields that show the weight of the product itself, in kilograms. */
    private const array OWN_FIELDS = ['gross_weight', 'net_weight'];

    /** The mapped value is the very weight that `product.weight` already carries. */
    public static function isSentByProduct(MappedFieldValue $mapped, ?float $shippingWeight): bool
    {
        return in_array($mapped->internalCode, self::OWN_FIELDS, true) && is_numeric($mapped->value)
            && abs((float) $mapped->value - ($shippingWeight ?? 0.0)) < 0.0000005;
    }

    public static function resolveFromAggregate(ProductExecutionAggregate $aggregate): ?float
    {
        return self::resolve($aggregate->grossWeightKg, $aggregate->netWeightKg);
    }

    public static function resolve(?float $grossWeightKg, ?float $netWeightKg): ?float
    {
        $candidate = $grossWeightKg ?? $netWeightKg;

        if ($candidate === null || $candidate <= 0) {
            return null;
        }

        return $candidate;
    }
}
