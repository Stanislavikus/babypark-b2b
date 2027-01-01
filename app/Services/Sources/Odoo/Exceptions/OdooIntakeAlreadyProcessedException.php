<?php

namespace App\Services\Sources\Odoo\Exceptions;

use RuntimeException;

final class OdooIntakeAlreadyProcessedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('odoo.intake.errors.already_processed'));
    }
}
