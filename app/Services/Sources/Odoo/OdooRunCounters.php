<?php

namespace App\Services\Sources\Odoo;

final class OdooRunCounters
{
    /**
     * Per-model read chains with a full last page still pending (`resume` in cursor JSON is source of truth).
     *
     * @param  list<string>  $scopesWithMorePages
     */
    public function __construct(
        public int $read = 0,
        public int $created = 0,
        public int $changed = 0,
        public bool $hasMorePages = false,
        public bool $success = true,
        public ?string $errorCode = null,
        public ?array $lastPageKey = null,
        public array $scopesWithMorePages = [],
        public bool $readScopeLimitReached = false,
    ) {}

    public function merge(self $other): self
    {
        $scopesWithMorePages = array_values(array_unique([
            ...$this->scopesWithMorePages,
            ...$other->scopesWithMorePages,
        ]));

        return new self(
            read: $this->read + $other->read,
            created: $this->created + $other->created,
            changed: $this->changed + $other->changed,
            hasMorePages: $scopesWithMorePages !== [],
            success: $this->success && $other->success,
            errorCode: $this->errorCode ?? $other->errorCode,
            lastPageKey: $other->lastPageKey ?? $this->lastPageKey,
            scopesWithMorePages: $scopesWithMorePages,
            readScopeLimitReached: $this->readScopeLimitReached || $other->readScopeLimitReached,
        );
    }
}
