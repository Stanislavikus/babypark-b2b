<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One generation of the connection to a receiver. After a recovery there is a new one, and nothing of the old one is valid. */
final class ClassificationConnection extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'receiver_id',
        'is_open',
        'reconciled_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'is_open' => 'boolean',
            'reconciled_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(ClassificationReceiver::class, 'receiver_id');
    }
}
