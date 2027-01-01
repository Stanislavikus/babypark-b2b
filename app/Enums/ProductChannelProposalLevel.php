<?php

namespace App\Enums;

/** How sure the platform is of a proposal. The platform decides it, a person never sets it up (ADR-103). */
enum ProductChannelProposalLevel: string
{
    /** An approved rule gives one answer and nothing contradicts it. */
    case Exact = 'exact';

    /** Good reasons, a person looks at the group and confirms it. */
    case Confirm = 'confirm';

    /** Something contradicts it, or there is no proposal at all: a person decides about the product. */
    case Individual = 'individual';

    public function atMost(self $level): self
    {
        $order = [self::Exact, self::Confirm, self::Individual];

        return $order[max(array_search($this, $order, true), array_search($level, $order, true))];
    }
}
