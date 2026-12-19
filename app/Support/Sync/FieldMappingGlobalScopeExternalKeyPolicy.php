<?php

namespace App\Support\Sync;

use App\Support\Connectors\AdobePaaS\AdobeProductRoutingFieldPolicy;

final class FieldMappingGlobalScopeExternalKeyPolicy
{
    /** @var list<string> */
    private const GLOBAL_ONLY_EXTERNAL_KEYS = [
        'sku',
        'name',
        'status',
        'price',
        'visibility',
        'type_id',
        'attribute_set_id',
    ];

    public static function isGlobalScopeOnly(?string $externalFieldKey): bool
    {
        if (! is_string($externalFieldKey) || $externalFieldKey === '') {
            return false;
        }

        if (AdobeProductRoutingFieldPolicy::isRoutingExternalKey($externalFieldKey)) {
            return true;
        }

        return in_array($externalFieldKey, self::GLOBAL_ONLY_EXTERNAL_KEYS, true);
    }
}
