<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One review or question from the internet with its source. It never counts as a review of the shop itself. */
class BuyerVoiceRecord extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'buyer_voice_lookup_id', 'text', 'title', 'rating', 'rating_max', 'source_name', 'source_url', 'published_at', 'fingerprint',
    ];

    protected function casts(): array
    {
        return ['rating' => 'decimal:2', 'rating_max' => 'decimal:2', 'published_at' => 'datetime'];
    }
}
