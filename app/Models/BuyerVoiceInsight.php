<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What buyers like in a model and what they complain about. Each theme knows the reviews it comes from. */
class BuyerVoiceInsight extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /** Fewer reviews, or all of them from one shop, are not shown to buyers. */
    public const MIN_REVIEWS = 10;

    public const MIN_SHOPS = 2;

    /** A statement for buyers is repeated by so many of them. */
    public const MIN_REPEATS = 3;

    protected $fillable = ['workspace_id', 'model_key', 'reviews', 'shops', 'is_doubtful', 'themes', 'failure'];

    protected function casts(): array
    {
        return ['reviews' => 'integer', 'shops' => 'integer', 'is_doubtful' => 'boolean', 'themes' => 'array', 'failure' => AiFailure::class];
    }

    /** @return list<array{is_like: bool, texts: array<string, string>, question: string, is_safety: bool, reviews: list<int>}> */
    public function repeatedThemes(): array
    {
        return array_values(array_filter($this->themes ?? [], static fn (array $theme): bool => count($theme['reviews']) >= self::MIN_REPEATS));
    }

    /** @param list<string> $languages */
    public function isWrittenIn(array $languages): bool
    {
        return array_all($this->themes ?? [], static fn (array $theme): bool => array_diff($languages, array_keys($theme['texts'])) === []);
    }

    public function isFitForBuyers(): bool
    {
        return ! $this->is_doubtful && $this->reviews >= self::MIN_REVIEWS && $this->shops >= self::MIN_SHOPS && $this->repeatedThemes() !== [];
    }
}
