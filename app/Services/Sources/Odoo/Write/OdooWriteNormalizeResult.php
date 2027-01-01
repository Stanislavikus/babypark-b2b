<?php

namespace App\Services\Sources\Odoo\Write;

final readonly class OdooWriteNormalizeResult
{
    public function __construct(
        public OdooWriteNormalizedOutcome $outcome,
        public ?string $reason = null,
        public ?string $currentName = null,
        public ?string $appliedValue = null,
    ) {}
}
