<?php

namespace App\Services\Fields;

use RuntimeException;

/** Somebody else has changed the very value this person is saving, while the card was open. */
final class FieldCardChangedException extends RuntimeException
{
    /** @param array<string, mixed> $now value of the card => what is saved now */
    public function __construct(public readonly array $now)
    {
        parent::__construct('The card of the field has been changed by somebody else.');
    }
}
