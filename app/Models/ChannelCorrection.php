<?php

namespace App\Models;

use App\Enums\ChannelCorrectionKind;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One change of many products of a channel that can be looked at and taken back (ADR-103). */
final class ChannelCorrection extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'connector_account_id',
        'user_id',
        'kind',
        'products_count',
        'problems_count',
        'undone_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ChannelCorrectionKind::class,
            'undone_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(ChannelCorrectionChange::class);
    }
}
