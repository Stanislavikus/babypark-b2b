<?php

namespace App\Services\Sources\Odoo\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class OdooAccessDeniedException extends HttpException
{
    public function __construct()
    {
        parent::__construct(403, __('odoo.errors.access_denied'));
    }
}
