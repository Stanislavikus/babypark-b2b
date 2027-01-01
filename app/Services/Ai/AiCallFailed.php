<?php

namespace App\Services\Ai;

use App\Enums\AiFailure;
use RuntimeException;

/** Carries only a reason and an HTTP status: provider messages and request details never reach logs or the UI. */
final class AiCallFailed extends RuntimeException
{
    public function __construct(
        public readonly AiFailure $reason,
        public readonly ?int $httpStatus = null,
        public readonly bool $mayHaveBeenCharged = false,
    ) {
        parent::__construct('AI call failed: '.$reason->value);
    }
}
