<?php

namespace App\Services\Sources\Odoo;

final class OdooRunCounters
{
    public function __construct(
        public int $read = 0,
        public int $created = 0,
        public int $changed = 0,
        public bool $hasMorePages = false,
        public bool $success = true,
        public ?string $errorCode = null,
        public ?array $lastPageKey = null,
    ) {}

    public function merge(self $other): self
    {
        return new self(
            read: $this->read + $other->read,
            created: $this->created + $other->created,
            changed: $this->changed + $other->changed,
            hasMorePages: $other->hasMorePages,
            success: $this->success && $other->success,
            errorCode: $this->errorCode ?? $other->errorCode,
        );
    }
}
