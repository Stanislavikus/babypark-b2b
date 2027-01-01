<?php

namespace App\Services\Ai;

use App\Models\AiConnection;
use Illuminate\Support\Str;

/** One paid request to a search data service made by `$workspaceId`. The price is known before it is sent. */
final readonly class DataCall
{
    public string $batchId;

    /**
     * @param  array<mixed>  $body
     * @param  string|null  $taskLimitUsd  all spending of the workspace on this task may not exceed it
     */
    public function __construct(
        public AiConnection $connection,
        public string $workspaceId,
        public string $task,
        public DataEndpoint $endpoint,
        public array $body,
        public string $estimateUsd,
        public ?string $taskLimitUsd = null,
        ?string $batchId = null,
    ) {
        $this->batchId = $batchId ?? (string) Str::uuid();
    }

    public function requestHash(): string
    {
        return hash('sha256', $this->endpoint->value."\0".json_encode($this->body, JSON_THROW_ON_ERROR));
    }
}
