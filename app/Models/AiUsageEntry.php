<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One provider call. Request and response texts are deliberately not stored. */
class AiUsageEntry extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'ai_usage_ledger';

    protected $fillable = [
        'workspace_id',
        'ai_connection_id',
        'ai_model_id',
        'product_id',
        'batch_id',
        'task',
        'driver',
        'model_id',
        'input_tokens',
        'output_tokens',
        'thinking_tokens',
        'cost_usd',
        'outcome',
        'failure',
        'http_status',
        'duration_ms',
        'prompt_version',
        'request_hash',
    ];

    protected function casts(): array
    {
        return [
            'outcome' => AiUsageOutcome::class,
            'failure' => AiFailure::class,
            'cost_usd' => 'decimal:6',
        ];
    }
}
