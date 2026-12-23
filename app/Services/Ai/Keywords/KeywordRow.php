<?php

namespace App\Services\Ai\Keywords;

use App\Enums\AiKeywordDecision;
use App\Enums\AiKeywordReason;
use App\Enums\AiSearchIntent;

final readonly class KeywordRow
{
    public function __construct(
        public string $phrase,
        public string $language,
        public Demand $demand,
        public AiSearchIntent $intent,
        public AiKeywordDecision $decision,
        public AiKeywordReason $reason,
        public bool $namesModel = false,
        public bool $namesType = false,
        public ?string $group = null,
    ) {}

    public function with(?AiKeywordDecision $decision = null, ?AiKeywordReason $reason = null, ?string $group = null): self
    {
        return new self(
            $this->phrase,
            $this->language,
            $this->demand,
            $this->intent,
            $decision ?? $this->decision,
            $reason ?? $this->reason,
            $this->namesModel,
            $this->namesType,
            $group ?? $this->group,
        );
    }
}
