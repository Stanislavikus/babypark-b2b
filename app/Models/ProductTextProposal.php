<?php

namespace App\Models;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\TextProposalState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One proposed text next to the one it would replace. It reaches the product only when a person accepts it. */
final class ProductTextProposal extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'product_text_run_id', 'product_id', 'connector_account_id', 'field', 'locale',
        'before', 'before_origin', 'text', 'data_hash', 'other_texts', 'reason', 'state', 'decided_by_user_id', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'field' => LocalizedProductField::class,
            'other_texts' => 'array',
            'before_origin' => LocalizedValueOrigin::class,
            'state' => TextProposalState::class,
            'decided_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
