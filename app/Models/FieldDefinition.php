<?php

namespace App\Models;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Enums\FieldOrigin;
use App\Enums\MeasureOrigin;
use App\Support\Catalog\Exceptions\ProductVariantStructureException;
use App\Support\Fields\MeasureUnits;
use App\Support\Sync\Exceptions\FieldDefinitionReferencedByFieldMappingException;
use App\Support\Workspace\BelongsToWorkspaceOrGlobal;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class FieldDefinition extends Model
{
    use BelongsToWorkspaceOrGlobal;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'code',
        'data_type',
        'scope',
        'created_via',
        'created_by_connector_account_id',
        'localized_labels',
        'description',
        'validation_rules',
        'unit',
        'tolerance_percent',
        'is_safety',
        'other_measures',
        'is_localizable',
        'is_multi_value',
        'status',
    ];

    protected static function booted(): void
    {
        static::saving(function (FieldDefinition $definition): void {
            if (! $definition->isDirty(['data_type', 'unit', 'tolerance_percent', 'is_safety'])) {
                return;
            }
            if (! $definition->isNumeric()) {
                $definition->unit = $definition->other_measures = null;
            } elseif (filled($definition->unit) && $definition->unit !== MeasureUnits::NONE && ! MeasureUnits::has($definition->unit)) {
                throw new InvalidArgumentException("Unknown unit of measure [{$definition->unit}].");
            }
            if ($definition->isDirty('unit') && ! $definition->allowsUnit($definition->unit)) {
                throw new InvalidArgumentException("The label of the field [{$definition->code}] does not measure in [{$definition->unit}].");
            }
            $definition->tolerance_percent = $definition->automaticTolerancePercent();
        });

        static::updating(function (FieldDefinition $definition): void {
            if (! $definition->isDirty(['workspace_id', 'data_type', 'validation_rules', 'is_localizable', 'is_multi_value', 'status'])) {
                return;
            }

            if ($definition->referencedByVariantAxis()) {
                throw ProductVariantStructureException::declaredAxisBlocksStructureChange();
            }
        });

        static::deleting(function (FieldDefinition $definition): void {
            $bindingIds = FieldBinding::withoutWorkspaceScope()
                ->where('field_definition_id', $definition->id)
                ->pluck('id');

            if ($bindingIds->isEmpty()) {
                return;
            }

            if (ProductVariantAxis::withoutWorkspaceScope()->whereIn('field_binding_id', $bindingIds)->exists()) {
                throw ProductVariantStructureException::declaredAxisBlocksStructureChange();
            }

            if (FieldMapping::withoutWorkspaceScope()->whereIn('field_binding_id', $bindingIds)->exists()) {
                throw FieldDefinitionReferencedByFieldMappingException::forDefinition($definition->id);
            }
        });
    }

    private function referencedByVariantAxis(): bool
    {
        $bindingIds = FieldBinding::withoutWorkspaceScope()
            ->where('field_definition_id', $this->id)
            ->pluck('id');

        return $bindingIds->isNotEmpty()
            && ProductVariantAxis::withoutWorkspaceScope()->whereIn('field_binding_id', $bindingIds)->exists();
    }

    protected function casts(): array
    {
        return [
            'data_type' => AttributeDataType::class,
            'scope' => AttributeScope::class,
            'created_via' => FieldOrigin::class,
            'status' => AttributeStatus::class,
            'localized_labels' => 'array',
            'validation_rules' => 'array',
            'tolerance_percent' => 'float',
            'is_safety' => 'boolean',
            'other_measures' => 'array',
            'is_localizable' => 'boolean',
            'is_multi_value' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function createdByConnectorAccount(): BelongsTo
    {
        return $this->belongsTo(ConnectorAccount::class, 'created_by_connector_account_id');
    }

    /** Fields of the platform tell it by their scope; an old field of a company may have no history. */
    public function origin(): FieldOrigin
    {
        return $this->scope === AttributeScope::WorkspaceCustom ? $this->created_via ?? FieldOrigin::Unknown : FieldOrigin::Platform;
    }

    public function fieldBindings(): HasMany
    {
        return $this->hasMany(FieldBinding::class);
    }

    public function importAliases(): HasMany
    {
        return $this->hasMany(WorkspaceImportAlias::class);
    }

    public function localizedLabel(?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $labels = $this->localized_labels ?? [];

        return $labels[$locale] ?? $labels['uk'] ?? $this->code;
    }

    public function isNumeric(): bool
    {
        return in_array($this->data_type, AttributeDataType::measurable(), true);
    }

    /** The unit a person has chosen, else the one of the platform's own column, else the one the label names. */
    public function measureUnit(): ?string
    {
        if (! $this->isNumeric() || $this->unit === MeasureUnits::NONE) {
            return null;
        }

        return $this->unit ?? $this->automaticUnit();
    }

    /** @return list<string>|null units in which the label can be measured; null when it does not say */
    public function allowedUnits(): ?array
    {
        return MeasureUnits::allowed($this->localized_labels ?? [], $this->code, $this->confirmedUnit());
    }

    /** Why the list of units is short. */
    public function unitHelp(): ?string
    {
        $unit = $this->confirmedUnit();

        return match (true) {
            $this->allowedUnits() === null => null,
            $unit !== null && MeasureUnits::fromLabels($this->localized_labels ?? [], $this->code) === null => __('field_measure.only_convertible', ['unit' => MeasureUnits::symbol($unit, app()->getLocale())]),
            default => __('field_measure.only_compatible'),
        };
    }

    /** The unit that is saved, not the one being chosen now. To measure something else, a person first saves «no unit». */
    public function confirmedUnit(): ?string
    {
        $unit = $this->platformUnit() ?? $this->getOriginal('unit');

        return $unit === MeasureUnits::NONE ? null : $unit;
    }

    /** «Висота» has centimetres, never kilograms. */
    public function allowsUnit(?string $unit): bool
    {
        return $unit === null || $unit === MeasureUnits::NONE || in_array($unit, $this->allowedUnits() ?? [$unit], true);
    }

    /** The unit without a person: the one of the platform's own column, else the one the label names. */
    public function automaticUnit(): ?string
    {
        return $this->platformUnit() ?? MeasureUnits::fromLabels($this->localized_labels ?? [], $this->code);
    }

    /** Null when the field is not a number. */
    public function measureOrigin(): ?MeasureOrigin
    {
        return match (true) {
            ! $this->isNumeric() => null,
            $this->unit === MeasureUnits::NONE => MeasureOrigin::NotNeeded,
            $this->unit !== null => MeasureOrigin::Chosen,
            $this->platformUnit() !== null => MeasureOrigin::Platform,
            $this->automaticUnit() !== null => MeasureOrigin::Label,
            // Nobody can change a field of the system, so nobody is asked.
            $this->scope === AttributeScope::System || MeasureUnits::isCountless($this->localized_labels ?? []) => MeasureOrigin::NotNeeded,
            default => MeasureOrigin::Missing,
        };
    }

    private function platformUnit(): ?string
    {
        return $this->scope === AttributeScope::System ? MeasureUnits::OF_COLUMNS[$this->code] ?? null : null;
    }

    /** By how many percent two proven numbers may differ and still be one value. Never for data about safety. */
    public function automaticTolerancePercent(): float
    {
        return $this->is_safety || ! $this->isNumeric() ? 0.0 : min(100.0, max(0.0, (float) $this->tolerance_percent));
    }

    public function visibilityRestricted(): bool
    {
        return $this->scope === AttributeScope::System
            && $this->code === 'internal_product_id';
    }

    public function computedValueLevelLabel(): string
    {
        $types = $this->fieldBindings
            ->pluck('object_type')
            ->map(fn ($type) => $type instanceof FieldObjectType ? $type->value : (string) $type)
            ->unique()
            ->values();

        $hasProduct = $types->contains('product');
        $hasVariant = $types->contains('product_variant');

        if ($hasProduct && $hasVariant) {
            return 'Обидва';
        }

        if ($hasProduct) {
            return 'Товар';
        }

        if ($hasVariant) {
            return 'Варіант';
        }

        return '—';
    }
}
