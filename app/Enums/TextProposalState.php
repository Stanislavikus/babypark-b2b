<?php

namespace App\Enums;

/** Way of one proposed text from the model to the product. */
enum TextProposalState: string
{
    /** Passed the checks and waits for a person. */
    case Proposed = 'proposed';

    /** Broke a rule, so there is a reason and no text. */
    case LeftOut = 'left_out';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Undone = 'undone';

    public function label(): string
    {
        return __('ai.texts.states.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Proposed => 'info',
            self::LeftOut => 'warning',
            self::Accepted => 'success',
            self::Declined, self::Undone => 'gray',
        };
    }
}
