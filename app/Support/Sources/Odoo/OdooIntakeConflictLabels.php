<?php

namespace App\Support\Sources\Odoo;

final class OdooIntakeConflictLabels
{
    public static function label(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $key = 'odoo.intake.conflicts.'.$code;
        $translated = __($key);

        return $translated !== $key ? $translated : $code;
    }
}
