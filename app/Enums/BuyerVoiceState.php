<?php

namespace App\Enums;

/** Where the search for one model in one country stands. */
enum BuyerVoiceState: string
{
    /** Saved before the paid request, so a request without an answer is never sent again by itself. */
    case Planned = 'planned';
    case Searching = 'searching';
    /** Taken by one run right before it pays for the reviews, so another run does not pay for them too. */
    case Ordering = 'ordering';
    case Reading = 'reading';
    case Done = 'done';
    /** The service has no product that surely is this model. */
    case NotFound = 'not_found';
    /** The model is there and nobody has said anything about it. */
    case Nothing = 'nothing';
    case Failed = 'failed';

    public function isWaiting(): bool
    {
        return $this === self::Searching || $this === self::Reading;
    }
}
