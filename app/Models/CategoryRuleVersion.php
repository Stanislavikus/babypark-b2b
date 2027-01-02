<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** What a rule about categories was based on, version by version. */
final class CategoryRuleVersion extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'rule_key',
        'rule_id',
        'version',
        'basis',
        'fingerprint',
    ];

    protected static function booted(): void
    {
        self::updating(static fn () => throw new LogicException('History is never rewritten.'));
        self::deleting(static fn () => throw new LogicException('History is never erased.'));
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'basis' => 'array',
        ];
    }
}
