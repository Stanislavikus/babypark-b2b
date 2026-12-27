<?php

namespace App\Models;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A text of a product written for one channel. Without a row the channel gets the common text of the product. */
final class ProductChannelText extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'product_id', 'connector_account_id', 'field', 'locale', 'text', 'origin', 'confirmed_by_user_id'];

    protected function casts(): array
    {
        return ['field' => LocalizedProductField::class, 'origin' => LocalizedValueOrigin::class];
    }
}
