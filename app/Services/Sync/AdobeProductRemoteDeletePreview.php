<?php

namespace App\Services\Sync;

final readonly class AdobeProductRemoteDeletePreview
{
    /**
     * @param  list<string>  $warningKeys
     */
    public function __construct(
        public string $sku,
        public ?string $name,
        public ?int $entityId,
        public ?int $status,
        public ?string $typeId,
        public ?int $configurableChildCount,
        public array $warningKeys,
        public ?string $blockingReasonCode = null,
    ) {}

    public function isBlocked(): bool
    {
        return $this->blockingReasonCode !== null;
    }
}
