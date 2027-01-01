<?php

namespace App\Models;

use App\Enums\ChannelCorrectionField;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The value of one field before and after. A null value means that there was no decision and the rule answered. */
final class ChannelCorrectionChange extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'channel_correction_id',
        'product_id',
        'category_id',
        'field',
        'before',
        'after',
        'before_label',
        'after_label',
        'reason',
        'outcome_before',
        'lost_fields_before',
        'checks_before',
        'undone_at',
        'undone_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'field' => ChannelCorrectionField::class,
            'before' => 'array',
            'after' => 'array',
            'checks_before' => 'array',
            'undone_at' => 'datetime',
        ];
    }

    public function correction(): BelongsTo
    {
        return $this->belongsTo(ChannelCorrection::class, 'channel_correction_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
