<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Why the status of a product is not sent to Odoo now. The row goes away with the next successful check. */
final class OdooStatusHold extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'workspace_id',
        'product_id',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
