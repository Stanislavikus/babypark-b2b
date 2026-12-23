<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Keys of an external service. `workspace_id` is the owner, not the user: null means the platform owns the connection
 * and workspaces use it within the limits the platform gave them. Who used it is written in AiUsageEntry.
 */
class AiConnection extends Model
{
    use HasUuids;

    public const CHECK_OK = 'ok';

    /** Value of the generated `owner_key` for platform connections. */
    public const PLATFORM_OWNER = 'platform';

    protected $hidden = ['credentials'];

    protected $fillable = [
        'workspace_id',
        'driver',
        'label',
        'credentials',
        'is_enabled',
        'balance_usd',
        'last_check_at',
        'last_check_status',
        'models_synced_at',
    ];

    protected $attributes = ['is_enabled' => false];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_enabled' => 'boolean',
            'balance_usd' => 'decimal:4',
            'last_check_at' => 'datetime',
            'models_synced_at' => 'datetime',
        ];
    }

    /** Connections a workspace may spend through: the platform's and its own. */
    public static function usableBy(string $workspaceId): Builder
    {
        return static::query()->whereIn('owner_key', [self::PLATFORM_OWNER, $workspaceId]);
    }

    public static function ownedByPlatform(): Builder
    {
        return static::query()->where('owner_key', self::PLATFORM_OWNER);
    }

    public function isPlatformOwned(): bool
    {
        return $this->workspace_id === null;
    }

    /** Language models have prices and a model list; data services answer keyword and search requests. */
    public function providesModels(): bool
    {
        return config("ai_gateway.drivers.{$this->driver}.kind") === 'model';
    }

    /** @return list<string> */
    public static function credentialFields(?string $driver): array
    {
        return $driver === null ? [] : config("ai_gateway.drivers.{$driver}.credentials", ['api_key']);
    }

    public function models(): HasMany
    {
        return $this->hasMany(AiModel::class);
    }
}
