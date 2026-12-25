<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Enums\BuyerVoiceKind;
use App\Enums\BuyerVoiceState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Search for reviews or questions about one model in one country. */
class BuyerVoiceLookup extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'kind', 'model_key', 'brand', 'model', 'country', 'state', 'failure', 'task_id', 'found_id', 'found_title', 'found_reviews',
    ];

    protected function casts(): array
    {
        return ['kind' => BuyerVoiceKind::class, 'state' => BuyerVoiceState::class, 'failure' => AiFailure::class, 'found_reviews' => 'integer'];
    }

    public function records(): HasMany
    {
        // The parent is already chosen by workspace, also in a console command.
        return $this->hasMany(BuyerVoiceRecord::class)->withoutGlobalScopes();
    }
}
