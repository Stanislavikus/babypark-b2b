<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The single row that limits all spending through platform connections. */
class AiPlatformSettings extends Model
{
    public const ID = 1;

    protected $table = 'ai_platform_settings';

    public $incrementing = false;

    protected $fillable = ['is_enabled', 'budget_total_usd'];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'budget_total_usd' => 'decimal:4',
        ];
    }

    public static function current(): self
    {
        return self::query()->findOrFail(self::ID);
    }
}
