<?php

namespace App\Models;

use App\Services\Ai\BuyerVoice\BuyerVoiceFactObserver;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy(BuyerVoiceFactObserver::class)]
class VariantFieldValue extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'workspace_id',
        'variant_id',
        'field_binding_id',
        'value_text',
        'value_num',
        'value_jsonb',
    ];

    protected function casts(): array
    {
        return [
            'value_num' => 'decimal:6',
            'value_jsonb' => 'array',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function fieldBinding(): BelongsTo
    {
        return $this->belongsTo(FieldBinding::class);
    }
}
