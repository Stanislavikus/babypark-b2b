<?php

namespace App\Enums;

/** What one start of the work on reviews may pay for. */
enum BuyerVoiceStep: string
{
    case All = 'all';

    /** Search and reviews, no AI model. */
    case Collect = 'collect';

    /** The AI model on reviews collected before, no search. */
    case Analyse = 'collected';

    /** Nothing: a person was told that it is free, so whatever has changed since then waits for another start. */
    case Free = 'free';

    public function searches(): bool
    {
        return $this === self::All || $this === self::Collect;
    }
}
