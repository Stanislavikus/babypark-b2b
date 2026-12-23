<?php

namespace App\Services\Ai;

use App\Models\AiModel;
use Closure;
use Illuminate\Support\Str;

/**
 * One paid structured request made by `$workspaceId`, which may use a model it does not own. `$schema` receives an Illuminate JsonSchema builder and returns its properties.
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
    ) {
        $this->batchId = $batchId ?? (string) Str::uuid();
    }

    /** Upper estimate: Cyrillic is two bytes a letter, so bytes / 3 overstates real token counts. */
    public function estimatedInputTokens(): int
    {
        return intdiv(strlen($this->instructions) + strlen($this->prompt), 3) + 1_000;
    }

    public function requestHash(): string
    {
        return hash('sha256', implode("\0", [$this->model->model_id, $this->instructions, $this->prompt]));
    }
}
