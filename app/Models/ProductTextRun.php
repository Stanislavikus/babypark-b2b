<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One start of writing texts: what was ordered, for which products, what it has cost. */
final class ProductTextRun extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'user_id', 'connector_account_id', 'choice', 'pending_ids', 'current_product_id', 'products', 'ordered', 'agreed_usd', 'cost_usd', 'failure', 'finished_at'];

    protected function casts(): array
    {
        return ['choice' => 'array', 'pending_ids' => 'array', 'ordered' => 'array', 'current_product_id' => 'integer', 'products' => 'integer', 'failure' => AiFailure::class, 'finished_at' => 'datetime'];
    }

    public function proposals(): HasMany
    {
        // The parent is already chosen by workspace, also in the queue.
        return $this->hasMany(ProductTextProposal::class)->withoutGlobalScopes();
    }
}
