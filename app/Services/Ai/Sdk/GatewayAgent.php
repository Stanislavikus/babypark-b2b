<?php

namespace App\Services\Ai\Sdk;

use App\Services\Ai\AiCall;
use Laravel\Ai\StructuredAnonymousAgent;

final class GatewayAgent extends StructuredAnonymousAgent
{
    private ?int $outputLimit = null;

    private ?float $samplingTemperature = null;

    public static function for(AiCall $call): self
    {
        $agent = new self($call->instructions, [], [], $call->schema);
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
