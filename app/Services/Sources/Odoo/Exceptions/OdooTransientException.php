<?php

namespace App\Services\Sources\Odoo\Exceptions;

final class OdooTransientException extends OdooClientException
{
    public function __construct(
        string $message = '',
        public readonly ?int $retryAfterSeconds = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
