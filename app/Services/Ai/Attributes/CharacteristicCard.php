<?php

namespace App\Services\Ai\Attributes;

use App\Enums\AttributeDataType;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use App\Models\ProductFieldValue;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\Fields\Exceptions\FieldValueWriterException;
use App\Services\Fields\GovernedDynamicFieldValueWriter;

/** Reads and writes characteristics in cards of products. A value that changed meanwhile is never overwritten. */
final class CharacteristicCard
{
    public function __construct(private readonly GovernedDynamicFieldValueWriter $writer) {}

    /**
     * Places of values. A field of a variant has a place only when the product has one variant: with several it is unknown of which.
     *
     * @param  list<string>  $codes
     * @param  list<int>  $productIds
     * @return array<int, array<string, array{definition: string, target: string, id: int, binding: string, type: string, value: string|null}>> product => code => place
     */
    public function places(Workspace $workspace, array $codes, array $productIds): array
    {
        $own = static fn ($query) => $query->whereNull('workspace_id')->orWhere('workspace_id', $workspace->id);
        $bindings = FieldBinding::withoutWorkspaceScope()
            ->where($own)->where('status', AttributeStatus::Active)->where('storage_type', AttributeStorageType::Dynamic)
            ->whereIn('object_type', [FieldObjectType::Product, FieldObjectType::ProductVariant])
            ->whereHas('fieldDefinition', static fn ($query) => $query->withoutGlobalScopes()->where($own)->whereIn('code', $codes)
                ->where('status', AttributeStatus::Active)->where('is_localizable', false))
            ->with(['fieldDefinition' => static fn ($query) => $query->withoutGlobalScopes()])->get()
            // A field of both levels is filled in the product.
            ->sortBy(static fn (FieldBinding $binding): int => $binding->object_type === FieldObjectType::Product ? 1 : 0)
            ->keyBy(static fn (FieldBinding $binding): string => $binding->fieldDefinition->code);
        $variants = ProductVariant::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('product_id', $productIds)
            ->get(['id', 'product_id'])->groupBy('product_id');
        $values = [];
        foreach ([[FieldObjectType::Product, ProductFieldValue::class, 'product_id', $productIds], [FieldObjectType::ProductVariant, VariantFieldValue::class, 'variant_id', $variants->flatten(1)->pluck('id')->all()]] as [$object, $model, $column, $owners]) {
            foreach ($model::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('field_binding_id', $bindings->pluck('id'))->whereIn($column, $owners)->get() as $slot) {
                $values[$object->value][(int) $slot->{$column}][(string) $slot->field_binding_id] = self::plain($slot->value_text ?? $slot->value_num ?? $slot->value_jsonb);
            }
        }

        $places = [];
        foreach ($productIds as $productId) {
            foreach ($bindings as $code => $binding) {
                $isVariant = $binding->object_type === FieldObjectType::ProductVariant;
                $ofProduct = $variants->get($productId, collect());
                if ($isVariant && $ofProduct->count() !== 1) {
                    continue;
                }
                $id = $isVariant ? (int) $ofProduct->first()->id : $productId;
                $places[$productId][$code] = [
                    'definition' => (string) $binding->field_definition_id, 'target' => $binding->object_type->value, 'id' => $id, 'binding' => (string) $binding->id,
                    'type' => $binding->fieldDefinition->data_type->value, 'value' => $values[$binding->object_type->value][$id][(string) $binding->id] ?? null,
                ];
            }
        }

        return $places;
    }

    /** @param array{target: string, id: int, binding: string, type: string, value: string|null} $place */
    public function put(Workspace $workspace, array $place, string $value): bool
    {
        try {
            $this->writer->setIfCurrentValue((string) $workspace->id, FieldObjectType::from($place['target']), $place['id'], $place['binding'],
                $place['value'] === null ? null : self::payload($place['type'], $place['value']), self::payload($place['type'], $value));
        } catch (FieldValueWriterException) {
            return false;
        }

        return true;
    }

    /** @param array{target: string, id: int, binding: string, type: string, value: string|null} $place */
    public function clear(Workspace $workspace, array $place): bool
    {
        try {
            $this->writer->clearIfCurrentValue((string) $workspace->id, FieldObjectType::from($place['target']), $place['id'], $place['binding'], self::payload($place['type'], (string) $place['value']));
        } catch (FieldValueWriterException) {
            return false;
        }

        return true;
    }

    /** One value has one spelling: "15.000000" and "15" are the same number. */
    public static function plain(mixed $value): ?string
    {
        return match (true) {
            $value === null || $value === '' || $value === [] => null,
            is_array($value) => count($value) === 1 ? (string) reset($value) : json_encode($value, JSON_THROW_ON_ERROR),
            is_string($value) && preg_match('/^-?\d+\.\d*$/', $value) === 1 => rtrim(rtrim($value, '0'), '.'),
            default => (string) $value,
        };
    }

    private static function payload(string $type, string $value): mixed
    {
        return match (AttributeDataType::from($type)) {
            AttributeDataType::MultiSelect => str_starts_with($value, '[') ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : [$value],
            AttributeDataType::Boolean => in_array($value, ['1', 'true'], true),
            default => $value,
        };
    }
}
