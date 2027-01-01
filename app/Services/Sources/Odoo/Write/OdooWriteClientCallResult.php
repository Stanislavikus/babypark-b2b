<?php

namespace App\Services\Sources\Odoo\Write;

final readonly class OdooWriteClientCallResult
{
    /**
     * @param  array<int|string, mixed>  $decoded
     */
    public function __construct(
        public array $decoded,
        public int $attempts,
        public int $httpStatus = 200,
    ) {}
}
