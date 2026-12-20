<?php

namespace App\Services\Sources\Odoo;

final readonly class OdooConnectionCheckResult
{
    public function __construct(
        public string $status,
        public ?int $templateCount = null,
        public ?string $logMessage = null,
    ) {}
}
