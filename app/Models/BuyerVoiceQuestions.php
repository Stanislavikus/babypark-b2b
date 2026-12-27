<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The work for one product and its result: questions of buyers. An answer names the characteristics it comes from;
 * without an answer the card lacks the data.
 */
class BuyerVoiceQuestions extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'buyer_voice_questions';

    protected $fillable = ['workspace_id', 'product_id', 'model_key', 'facts_hash', 'items', 'failure', 'is_waiting', 'started_by', 'emptied'];

    protected function casts(): array
    {
        return ['items' => 'array', 'failure' => AiFailure::class, 'is_waiting' => 'boolean', 'emptied' => 'array'];
    }

    /** Who asked for the reviews and so for the texts made of them. */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** @return list<array{question: array<string, string>, answer: array<string, string>|null, facts: list<string>, missing: string, is_safety: bool}> */
    public function answered(): array
    {
        return array_values(array_filter($this->items ?? [], static fn (array $item): bool => $item['answer'] !== null));
    }

    /** @return list<array{question: array<string, string>, answer: null, facts: list<string>, missing: string, is_safety: bool}> */
    public function unanswered(): array
    {
        return array_values(array_filter($this->items ?? [], static fn (array $item): bool => $item['answer'] === null));
    }
}
