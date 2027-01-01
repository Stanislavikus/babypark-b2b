<?php

namespace App\Services\Sources\Odoo\Write;

use App\Services\Sources\Odoo\Exceptions\OdooClientException;

class OdooWriteCallException extends OdooClientException
{
    public function __construct(
        public readonly int $attempts,
        public readonly string $failureReason,
        string $message,
        public readonly ?int $httpStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
