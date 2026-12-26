<?php

namespace App\Services\Ai;

final readonly class AiResult
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public array $data,
        public int $inputTokens,
        public int $outputTokens,
        public string $costUsd,
        public string $ledgerId,
        public int $webSearches = 0,
        /** @var array<string, string> address => text of every page the model read by itself */
        public array $pages = [],
    ) {}
}
