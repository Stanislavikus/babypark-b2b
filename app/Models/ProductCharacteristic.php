<?php

namespace App\Models;

use App\Enums\CharacteristicState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Where the value of a characteristic comes from, or why there is none. One row for a field of a product. */
final class ProductCharacteristic extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'product_id', 'field_definition_id', 'state', 'value', 'level', 'proven_by', 'identity', 'candidates', 'written', 'decided_by_user_id', 'searched_at',
    ];

    protected function casts(): array
    {
        return ['state' => CharacteristicState::class, 'candidates' => 'array', 'written' => 'array', 'searched_at' => 'datetime'];
    }
}
