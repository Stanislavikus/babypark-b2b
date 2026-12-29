<?php

namespace App\Enums;

/** What happens to one statement of reviews or one question by the rules of the shop. */
enum BuyerVoiceStatus: string
{
    case Shown = 'shown';

    /** Fewer buyers say it than the shop wants. */
    case Few = 'few';

    /** An answer has no value of a characteristic yet. */
    case Missing = 'missing';

    /** Taken out by a word of the shop. */
    case Skipped = 'skipped';

    /** Only a person may show it. */
    case Asks = 'asks';

    /** A person does not want to show it. */
    case Hidden = 'hidden';

    /** An answer written by a person for a value the characteristic no longer has. */
    case Outdated = 'outdated';

    public function label(): string
    {
        return __('buyer_voice.status.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Shown => 'success',
            self::Missing => 'danger',
            self::Asks, self::Outdated => 'warning',
            default => 'gray',
        };
    }
}
