<?php

namespace App\Enums;

/** How a change of many products in a channel came about. */
enum ChannelCorrectionKind: string
{
    case Exact = 'exact';
    case Confirmed = 'confirmed';
    case Chosen = 'chosen';
    case Rejected = 'rejected';
}
