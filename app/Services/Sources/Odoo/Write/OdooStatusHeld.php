<?php

namespace App\Services\Sources\Odoo\Write;

use RuntimeException;

/** The status cannot be told truthfully, so nothing is sent and Odoo keeps what it has. The reason is one of the constants. */
final class OdooStatusHeld extends RuntimeException
{
    public const string STORE_DISABLED = 'store_disabled';

    public const string STORE_AMBIGUOUS = 'store_ambiguous';

    public const string CATEGORY_UNRESOLVED = 'category_unresolved';

    public const string CATEGORY_MISSING = 'category_missing';

    public const string PATH_INCOMPLETE = 'path_incomplete';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Odoo status held: '.$reason);
    }
}
