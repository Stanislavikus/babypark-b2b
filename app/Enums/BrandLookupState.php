<?php

namespace App\Enums;

/** Where the search for data of a brand stands and what is left for a person. */
enum BrandLookupState: string
{
    case Waiting = 'waiting';
    case Running = 'running';
    /** Independent answers agree and the site was opened. */
    case Certain = 'certain';
    case Doubtful = 'doubtful';
    case ChooseLogo = 'choose_logo';
    /** Nothing is left to decide. */
    case Settled = 'settled';
    case NotFound = 'not_found';
    case Failed = 'failed';

    /** @return list<self> a person has something to decide */
    public static function open(): array
    {
        return [self::Certain, self::Doubtful, self::ChooseLogo];
    }

    public function isWorking(): bool
    {
        return in_array($this, [self::Waiting, self::Running], true);
    }

    public function label(): string
    {
        return __('brand_card.lookup_state.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Certain, self::Settled => 'success',
            self::Doubtful, self::ChooseLogo => 'warning',
            self::Failed => 'danger',
            default => 'gray',
        };
    }
}
