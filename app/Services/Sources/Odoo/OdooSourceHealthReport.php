<?php

namespace App\Services\Sources\Odoo;

final readonly class OdooSourceHealthReport
{
    /**
     * @param  array<string, array{state: string, failing_since?: string, last_success_at?: string, last_error_at?: string}>  $scopes
     * @param  array<string, int>  $recordCountsByState
     * @param  array<string, int>  $recordCountsByIntakeState
     * @param  list<string>  $keyWarnings
     */
    public function __construct(
        public array $scopes,
        public ?string $keyExpiresAt,
        public array $keyWarnings,
        public array $recordCountsByState,
        public array $recordCountsByIntakeState,
        public ?string $accountStatus = null,
    ) {}
}
