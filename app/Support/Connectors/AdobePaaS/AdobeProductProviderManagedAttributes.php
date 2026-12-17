<?php

namespace App\Support\Connectors\AdobePaaS;

final class AdobeProductProviderManagedAttributes
{
    /** @var list<string> */
    public const KEYS = [
        'created_at',
        'updated_at',
    ];

    public static function isProviderManaged(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }
}
