<?php

namespace App\Models;

use App\Services\Classification\DeliveryStatus;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A version of the tree or of the category of a product on its way to a receiver. What was sent once is repeated byte for byte. */
final class ClassificationDelivery extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const string TREE = 'tree';

    protected $fillable = [
        'workspace_id',
        'connection_id',
        'link_id',
        'stream',
        'version',
        'batch_id',
        'body',
        'status',
        'reason',
        'attempts',
        'next_attempt_at',
        'receipt',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'status' => DeliveryStatus::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'receipt' => 'array',
            'received_at' => 'datetime',
        ];
    }

    public function isTree(): bool
    {
        return $this->stream === self::TREE;
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(ClassificationConnection::class, 'connection_id');
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(ClassificationLink::class, 'link_id');
    }
}
