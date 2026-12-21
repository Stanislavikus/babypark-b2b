<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Models\SourceWriteOperation;

final readonly class OdooWriteBackPushResult
{
    public function __construct(
        public string $kind,
        public ?string $skipReason = null,
        public ?SourceWriteOperation $operation = null,
        public ?SourceWriteOperationStatus $status = null,
        public ?string $message = null,
    ) {}

    public static function skipped(string $reason): self
    {
        return new self('skipped', $reason);
    }

    public static function completed(SourceWriteOperation $operation): self
    {
        return new self(
            'completed',
            operation: $operation,
            status: $operation->status,
            message: $operation->reason,
        );
    }
}
