<?php

namespace App\Enums;

/** Who puts a prepared text for buyers into the card. */
enum BuyerVoiceMode: string
{
    /** What is ready goes in by itself while the trial stays inside its limits. */
    case Auto = 'auto';

    /** Everything is counted and shown, nothing is written. The start of every shop. */
    case Trial = 'trial';

    /** A person accepts each text, one by one or as a list. */
    case Hand = 'hand';
}
