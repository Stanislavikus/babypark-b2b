<?php

namespace App\Services\Ai;

use App\Models\AiModel;
use Closure;
use Illuminate\Support\Str;

/**
 * One paid structured request made by `$workspaceId`, which may use a model it does not own. `$schema` receives an Illuminate JsonSchema builder and returns its properties.
 * With `$webSearches` or `$webFetches` the model may search the internet and read pages by itself, with the tools of its provider:
 * at most that many times in one request.
 */
final readonly class AiCall
{
    public string $batchId;

    public function __construct(
        public AiModel $model,
        public string $workspaceId,
        public string $task,
        public string $instructions,
        public string $prompt,
        public Closure $schema,
        public int $maxOutputTokens,
        public ?float $temperature = null,
        public ?int $productId = null,
        public ?string $promptVersion = null,
        ?string $batchId = null,
        public int $webSearches = 0,
        public int $webFetches = 0,
    ) {
        $this->batchId = $batchId ?? (string) Str::uuid();
    }

    /** Upper estimate: Cyrillic is two bytes a letter, so bytes / 3 overstates real token counts. */
    public function estimatedInputTokens(): int
    {
        return intdiv(strlen($this->instructions) + strlen($this->prompt), 3) + 1_000;
    }

    public function usesWeb(): bool
    {
        return $this->webSearches > 0 || $this->webFetches > 0;
    }

    /** Upper estimate of what the results of searches and the read pages add to the input. */
    public function estimatedWebTokens(): int
    {
        return $this->webSearches * (int) config('ai_gateway.web_tools.tokens_per_search')
            + $this->webFetches * (int) config('ai_gateway.web_tools.tokens_per_fetch');
    }

    public function requestHash(): string
    {
        return hash('sha256', implode("\0", [$this->model->model_id, $this->instructions, $this->prompt, ...($this->usesWeb() ? [$this->webSearches, $this->webFetches] : [])]));
    }
}
