<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProblemKind;
use App\Enums\ProductChannelProposalLevel;

/** A value of the channel proposed instead of the current one. A person accepts it; it changes nothing by itself. */
final readonly class ProductChannelProposal
{
    public function __construct(
        public int $productId,
        public ProductChannelProblemKind $kind,
        public ?string $currentLabel,
        public string $proposedValue,
        public string $proposedLabel,
        public string $reason,
        public ?int $masterCategoryId = null,
        public ?string $masterCategoryName = null,
        public ProductChannelProposalLevel $level = ProductChannelProposalLevel::Confirm,
    ) {}

    /** Contradicting proposals are never part of a mass confirmation, only of a decision about one product. */
    public function canBeConfirmedInBulk(): bool
    {
        return $this->level !== ProductChannelProposalLevel::Individual;
    }

    /** The same change for the same reason, one decision for a person. */
    public function decision(): string
    {
        return substr(sha1(implode('|', [$this->kind->value, $this->currentLabel, $this->proposedValue, $this->reason])), 0, 12);
    }

    /** What a person confirms, with the category whose rule the confirmation may change. */
    public function identity(): string
    {
        return implode('|', [$this->productId, $this->kind->value, $this->proposedValue, $this->masterCategoryId, $this->level->value]);
    }
}
