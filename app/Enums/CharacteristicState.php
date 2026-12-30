<?php

namespace App\Enums;

/** What is known about one characteristic of one product. */
enum CharacteristicState: string
{
    /** The rule of proof is met: the value may go into the card. */
    case Proven = 'proven';

    /** Something was found, but it is not proven: one site, a dispute, words that fit no value of the list. */
    case Doubtful = 'doubtful';

    /** Searched for, and nobody states it. */
    case Missing = 'missing';

    /** The characteristic makes no sense for this product; only a person says so. */
    case NotApplicable = 'not_applicable';

    /** A person has said what is right. A search never changes it. */
    case Decided = 'decided';
}
