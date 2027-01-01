<?php

namespace App\Services\Ai\Sdk;

use App\Services\Ai\AiCall;
use Laravel\Ai\Providers\Tools\WebFetch;
use Laravel\Ai\Providers\Tools\WebSearch;
use Laravel\Ai\StructuredAnonymousAgent;

final class GatewayAgent extends StructuredAnonymousAgent
{
    private ?int $outputLimit = null;

    private ?float $samplingTemperature = null;

    public static function for(AiCall $call): self
    {
        $agent = new self($call->instructions, [], array_values(array_filter([
            $call->webSearches > 0 ? new WebSearch($call->webSearches) : null,
            // A page is cut at the size the budget reserved for it, so the estimate stays the highest possible bill.
            $call->webFetches > 0
                ? (new WebFetch($call->webFetches))->withProviderOptions(['max_content_tokens' => (int) config('ai_gateway.web_tools.tokens_per_fetch')])
                : null,
        ])), $call->schema);
        $agent->outputLimit = $call->maxOutputTokens;
        $agent->samplingTemperature = $call->temperature;

        return $agent;
    }

    public function maxTokens(): ?int
    {
        return $this->outputLimit;
    }

    public function temperature(): ?float
    {
        return $this->samplingTemperature;
    }
}
