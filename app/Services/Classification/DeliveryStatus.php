<?php

namespace App\Services\Classification;

enum DeliveryStatus: string
{
    /** Not sent yet, or sent without a known result: then it is repeated with the same id and body. */
    case Waiting = 'waiting';
    case Received = 'received';
    /** A newer version went instead of it after a pause, or the connection was renewed. The change itself stays in the history. */
    case Superseded = 'superseded';
    /** Refused; a person has to look at the cause. */
    case Failed = 'failed';
    /** Every attempt ended without an answer. */
    case Exhausted = 'exhausted';
}
