<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A model and its price belong to the owner of the connection, so they are stored once for all workspaces using it. */
class AiModel extends Model
{
    use HasUuids;

    public const SOURCE_API = 'api_list';

    public const SOURCE_MANUAL = 'manual';

    public const PRICE_HINT = 'default_hint';

    public const PRICE_MANUAL = 'manual';

    protected $fillable = [
        'owner_key',
        'ai_connection_id',
        'model_id',
        'display_name',
        'input_price_per_mtok',
        'output_price_per_mtok',
        'price_source',
        'is_enabled',
        'source',
        'capabilities',
        'last_seen_at',
    ];

    protected $attributes = ['is_enabled' => false];

    protected function casts(): array
    {
        return [
            'input_price_per_mtok' => 'decimal:6',
            'output_price_per_mtok' => 'decimal:6',
            'is_enabled' => 'boolean',
            'capabilities' => 'array',
            'last_seen_at' => 'datetime',
        ];
    }

    public function aiConnection(): BelongsTo
    {
        return $this->belongsTo(AiConnection::class, 'ai_connection_id');
    }

    public function hasPrice(): bool
    {
        return $this->input_price_per_mtok !== null && $this->output_price_per_mtok !== null;
    }
}
