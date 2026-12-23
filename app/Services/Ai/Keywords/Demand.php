<?php

namespace App\Services\Ai\Keywords;

use App\Enums\AiDemandState;
use App\Enums\AiFailure;

/** Monthly demand for one phrase, or the reason why it is unknown. */
final readonly class Demand
{
    private function __construct(
        public AiDemandState $state,
        public ?int $volume = null,
        /** The service answered for this spelling instead of the asked one. */
        public ?string $correctedTo = null,
        public ?AiFailure $failure = null,
    ) {}

    public static function measured(int $volume, ?string $correctedTo = null): self
    {
        return new self($volume > 0 ? AiDemandState::Known : AiDemandState::Zero, $volume, $correctedTo);
    }

    public static function noData(?string $correctedTo = null): self
    {
        return new self(AiDemandState::NoData, correctedTo: $correctedTo);
    }

    public static function notChecked(): self
    {
        return new self(AiDemandState::NotChecked);
    }

    public static function error(AiFailure $failure): self
    {
        return new self(AiDemandState::Error, failure: $failure);
    }

    public function label(): string
    {
        return $this->state->isMeasured() ? (string) $this->volume : __('ai.demand.'.$this->state->value);
    }
}
