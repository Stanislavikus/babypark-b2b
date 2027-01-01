<?php

namespace App\Models;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SourceWriteOperation extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'data_source_id',
        'source_record_id',
        'product_id',
        'external_id',
        'operation',
        'request_id',
        'payload_hash',
        'intended_value',
        'expected_name',
        'state',
        'state_version',
        'status',
        'reason',
        'applied_value',
        'http_status',
        'attempts',
        'requested_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'operation' => SourceWriteOperationType::class,
            'status' => SourceWriteOperationStatus::class,
            'state_version' => 'integer',
            'http_status' => 'integer',
            'attempts' => 'integer',
            'requested_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function sourceRecord(): BelongsTo
    {
        return $this->belongsTo(SourceRecord::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
