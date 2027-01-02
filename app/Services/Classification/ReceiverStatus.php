<?php

namespace App\Services\Classification;

enum ReceiverStatus: string
{
    /** A person has not switched it on, or has switched it off. Changes are kept. */
    case Off = 'off';
    case Active = 'active';
    /** The receiver refused access or does not answer. Goes on after a person has looked at it. */
    case Stopped = 'stopped';
}
