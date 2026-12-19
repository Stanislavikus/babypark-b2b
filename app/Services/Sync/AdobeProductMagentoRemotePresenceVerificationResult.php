<?php

namespace App\Services\Sync;

final readonly class AdobeProductMagentoRemotePresenceVerificationResult
{
    public function __construct(
        public string $sku,
        public bool $markedDeletedInRemote,
        public bool $clearedDeletedInRemote,
        public bool $presenceUnchanged,
        public ?string $reasonCode = null,
    ) {}
}
