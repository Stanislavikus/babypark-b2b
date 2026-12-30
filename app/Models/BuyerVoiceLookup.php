<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Enums\BuyerVoiceSearch;
use App\Enums\BuyerVoiceState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One search for reviews of one model: in one country, by name or by barcode. */
class BuyerVoiceLookup extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'search_by', 'model_key', 'brand', 'model', 'country', 'state', 'failure', 'task_id', 'found_id', 'found_title', 'found_reviews', 'offers', 'is_confirmed', 'confirmed_for',
    ];

    protected function casts(): array
    {
        return ['search_by' => BuyerVoiceSearch::class, 'state' => BuyerVoiceState::class, 'failure' => AiFailure::class, 'found_reviews' => 'integer', 'offers' => 'json:unicode', 'is_confirmed' => 'boolean', 'confirmed_for' => 'array'];
    }

    public function records(): HasMany
    {
        // The parent is already chosen by workspace, also in a console command.
        return $this->hasMany(BuyerVoiceRecord::class)->withoutGlobalScopes();
    }
}
