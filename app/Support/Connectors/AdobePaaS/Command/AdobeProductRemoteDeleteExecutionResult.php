<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Enums\SyncLiveOutcome;

final readonly class AdobeProductRemoteDeleteExecutionResult
{
    /**
     * @param  list<array{code: string, subject: ?string, context: array<string, scalar|null>}>  $findings
     */
    public function __construct(
        public SyncLiveOutcome $outcome,
        public string $reasonCode,
        public string $sku,
        public bool $deletedInRemote,
        public bool $linkPresenceUpdated,
        public int $consequentialWriteAttempts,
        public int $reconciliationGetAttempts,
        public array $findings = [],
    ) {}
}
