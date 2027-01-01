<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What a person has decided about one statement of a model, or about a whole topic for all models now and later. */
class BuyerVoiceDecision extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'process', 'model_key', 'subject', 'is_shown', 'texts', 'quotes', 'decided_by_user_id'];

    protected function casts(): array
    {
        return ['is_shown' => 'boolean', 'texts' => 'array', 'quotes' => 'array'];
    }
}
