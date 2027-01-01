<?php

namespace App\Enums;

/** What one row of the history changed. */
enum ChannelCorrectionField: string
{
    case Category = 'category';
    case AttributeSet = 'attribute_set';
    case Rule = 'rule';
    case Rejection = 'rejection';
}
