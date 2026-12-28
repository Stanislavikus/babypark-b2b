<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The work for one product and its result: questions of buyers with the characteristics that answer them. The answers themselves
 * are put together by `ProductQuestions`.
 */
class BuyerVoiceQuestions extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'buyer_voice_questions';

    protected $fillable = ['workspace_id', 'product_id', 'model_key', 'facts_hash', 'items', 'checked', 'edits', 'failure', 'is_waiting', 'is_stale', 'started_by', 'emptied'];

    protected function casts(): array
    {
        return ['items' => 'array', 'checked' => 'array', 'edits' => 'array', 'is_stale' => 'boolean', 'failure' => AiFailure::class, 'is_waiting' => 'boolean', 'emptied' => 'array'];
    }

    /** Who asked for the reviews and so for the texts made of them. */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }
}
