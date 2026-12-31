<?php

namespace App\Models;

use App\Services\Sync\ChannelUnitService;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FieldMapping extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'sync_configuration_id',
        'field_binding_id',
        'external_field_key',
        'external_unit',
        'adobe_product_attribute_set_id',
    ];

    /**
     * The units of the number on its way into the channel. Null when it goes as it is. «from» is null when the channel expects a unit
     * and nobody knows the one of the field: such a number is not sent. A plain count needs no unit.
     *
     * @return array{from: ?string, to: string}|null
     */
    public function unitConversion(): ?array
    {
        return $this->conversionTo(app(ChannelUnitService::class)->expected($this));
    }

    /**
     * unitConversion() when the unit the channel expects is already known.
     *
     * @return array{from: ?string, to: string}|null
     */
    public function conversionTo(?string $unit): ?array
    {
        $field = $unit === null ? null : $this->fieldBinding?->fieldDefinition;
        if ($field === null || ! $field->isNumeric()) {
            return null;
        }
        $from = $field->measureUnit();

        return $from === $unit || ($from === null && MeasureUnits::family($unit) === 'count')
            ? null
            : ['from' => $from, 'to' => $unit];
    }

    public function syncConfiguration(): BelongsTo
    {
        return $this->belongsTo(SyncConfiguration::class);
    }

    public function fieldBinding(): BelongsTo
    {
        return $this->belongsTo(FieldBinding::class);
    }

    public function adobeProductAttributeSet(): BelongsTo
    {
        return $this->belongsTo(AdobeProductAttributeSet::class, 'adobe_product_attribute_set_id');
    }

    public function optionMappings(): HasMany
    {
        return $this->hasMany(FieldOptionMapping::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
