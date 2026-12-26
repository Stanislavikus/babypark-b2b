<?php

namespace App\Support\Connectors\AdobePaaS;

final class AdobeProductProviderManagedAttributes
{
    /** @var list<string> */
    public const KEYS = [
        'created_at',
        'updated_at',
        'has_options',
        'required_options',
        'minimal_price',
        'old_id',
    ];

    public static function isProviderManaged(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }
}
