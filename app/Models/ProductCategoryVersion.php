<?php

namespace App\Models;

use App\Services\Catalog\Classification\CategoryRule;
use App\Services\Catalog\Classification\CategorySource;
use App\Services\Catalog\Classification\CategoryState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One change of the category of a product, or one word of a person about it. */
final class ProductCategoryVersion extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'product_id',
        'version',
        'operation',
        'category_id',
        'category_public_id',
        'tree_version',
        'source',
        'state',
        'decision_id',
        'decided_by',
        'actor_ref',
        'origin_actor_ref',
        'decided_at',
        'rule_id',
        'rule_version',
        'cause',
    ];

    protected static function booted(): void
    {
        self::updating(static fn () => throw new LogicException('History is never rewritten.'));
        self::deleting(static fn () => throw new LogicException('History is never erased.'));
    }

    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'version' => 'integer',
            'category_id' => 'integer',
            'tree_version' => 'integer',
            'source' => CategorySource::class,
            'state' => CategoryState::class,
            'decided_by' => 'integer',
            'decided_at' => 'datetime',
            'rule_version' => 'integer',
        ];
    }

    public function rule(): ?CategoryRule
    {
        return $this->rule_id === null ? null : new CategoryRule((string) $this->rule_id, $this->rule_version);
    }
}
