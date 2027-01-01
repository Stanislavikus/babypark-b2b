<?php

namespace App\Enums;

/** What is known about the demand for a phrase. Only the first two are an answer about demand. */
enum AiDemandState: string
{
    case Known = 'known';
    case Zero = 'zero';
    /** The service answered that it has no data. */
    case NoData = 'no_data';
    /** The phrase was not sent, or the answer does not mention it. */
    case NotChecked = 'not_checked';
    case Error = 'error';

    public function isMeasured(): bool
    {
        return $this === self::Known || $this === self::Zero;
    }
}
