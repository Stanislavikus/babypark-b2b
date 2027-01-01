<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Enums\BuyerVoiceDoubt;
use App\Services\Ai\BuyerVoice\BuyerVoiceAnalyst;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What buyers like in a model and what they complain about. Each theme knows the reviews it comes from. */
class BuyerVoiceInsight extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'model_key', 'reviews', 'shops', 'doubt', 'version', 'themes', 'checked', 'failure'];

    protected function casts(): array
    {
        return ['reviews' => 'integer', 'shops' => 'integer', 'doubt' => BuyerVoiceDoubt::class, 'themes' => 'array', 'checked' => 'array', 'failure' => AiFailure::class];
    }

    /** @param list<string> $languages */
    public function isWrittenIn(array $languages): bool
    {
        return array_all($this->themes ?? [], static fn (array $theme): bool => array_diff($languages, array_keys($theme['texts'])) === []);
    }

    /** Made by the instructions and checks of today. */
    public function isCurrent(): bool
    {
        return $this->version === BuyerVoiceAnalyst::VERSION;
    }
}
