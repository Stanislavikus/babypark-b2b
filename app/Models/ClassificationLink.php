<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A checked pair of our product and a card of the receiver. Another product or another card is always another link. */
final class ClassificationLink extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'receiver_id',
        'product_id',
        'source_record_id',
        'template_id',
        'is_open',
        'opened_by',
        'close_reason',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'template_id' => 'integer',
            'is_open' => 'boolean',
            'closed_at' => 'datetime',
        ];
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(ClassificationReceiver::class, 'receiver_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
