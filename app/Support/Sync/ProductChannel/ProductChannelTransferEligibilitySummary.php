<?php

namespace App\Support\Sync\ProductChannel;

final readonly class ProductChannelTransferEligibilitySummary
{
    /**
     * @param  list<string>  $transferableProductIds
     */
    public function __construct(
        public int $selected,
        public int $transferable,
        public int $skippedNotReady,
        public int $skippedNeedsTrust,
        public int $skippedInactive,
        public array $transferableProductIds = [],
    ) {}
}
