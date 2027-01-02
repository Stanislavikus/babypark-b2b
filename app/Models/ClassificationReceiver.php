<?php

namespace App\Models;

use App\Services\Classification\ReceiverStatus;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** An external system that takes the categories of products. Its id stays when the connection to it is renewed. */
final class ClassificationReceiver extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'data_source_id',
        'connector_account_id',
        'environment',
        'status',
        'stop_reason',
        'failures',
        'paused_until',
    ];

    protected function casts(): array
    {
        return [
            'status' => ReceiverStatus::class,
            'failures' => 'integer',
            'paused_until' => 'datetime',
        ];
    }

    public function connection(): HasOne
    {
        return $this->hasOne(ClassificationConnection::class, 'receiver_id')->where('is_open', true);
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class, 'data_source_id');
    }

    public function connectorAccount(): BelongsTo
    {
        return $this->belongsTo(ConnectorAccount::class, 'connector_account_id');
    }
}
