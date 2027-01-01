<?php

namespace App\Support\Sources\Odoo;

use App\Services\Sources\Odoo\OdooConnectionCheckResult;

final class OdooConnectionCheckMessages
{
    public static function forResult(OdooConnectionCheckResult $result): string
    {
        if ($result->status === 'ok') {
            return __('odoo.connection.check.ok', ['count' => $result->templateCount ?? 0]);
        }

        $key = 'odoo.connection.check.'.$result->status;

        $translated = __($key);

        return $translated !== $key ? $translated : __('odoo.connection.check.protocol_error');
    }
}
