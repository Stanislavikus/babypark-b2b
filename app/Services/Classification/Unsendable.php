<?php

namespace App\Services\Classification;

use RuntimeException;

/** Our own data does not fit the contract. Nothing is cut off or repaired on the way: a person sees the reason. */
final class Unsendable extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Classification cannot be sent: '.$reason);
    }
}
