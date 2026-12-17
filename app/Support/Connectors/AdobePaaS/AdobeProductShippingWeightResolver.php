<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Support\Sync\Preview\ProductExecutionAggregate;

final class AdobeProductShippingWeightResolver
{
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
