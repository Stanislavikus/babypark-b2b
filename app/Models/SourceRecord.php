<?php

namespace App\Models;

use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceRecordState;
use App\Services\Ai\BuyerVoice\BuyerVoiceCardObserver;
use App\Services\Classification\ClassificationLinks;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy(BuyerVoiceCardObserver::class)]
final class SourceRecord extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'data_source_id',
        'external_model',
        'external_id',
        'external_uid',
        'parent_external_id',
        'product_id',
        'product_variant_id',
        'sku',
        'barcode',
        'source_state',
        'intake_state',
        'conflict_code',
        'source_updated_at',
        'source_hash',
        'source_snapshot',
        'accepted_hash',
        'accepted_snapshot',
        'first_seen_at',
        'last_seen_at',
        'last_synced_at',
        'missing_streak',
    ];

    protected static function booted(): void
    {
        // A card given to another product is another pair for everybody who was told about the first one.
        self::updated(static function (SourceRecord $record): void {
            if ($record->wasChanged(['product_id', 'external_id', 'external_model', 'data_source_id'])) {
                app(ClassificationLinks::class)->recordChanged($record);
            }
        });
        self::deleted(static fn (SourceRecord $record) => app(ClassificationLinks::class)->recordChanged($record));
    }

    protected function casts(): array
    {
        return [
            'source_state' => SourceRecordState::class,
            'intake_state' => SourceRecordIntakeState::class,
            'source_snapshot' => 'array',
            'accepted_snapshot' => 'array',
            'source_updated_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'missing_streak' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
