<?php

namespace App\Services\ProductImport;

use App\Enums\AttributeDataType;

final class ProductImportFieldCoercion
{
    /** @var array<string, string> Canonical storage units (registry + ProductResource labels). */
    public const STORAGE_UNITS_BY_CODE = [
        'net_weight' => 'kg',
        'gross_weight' => 'kg',
        'width_mm' => 'mm',
        'height_mm' => 'mm',
        'depth_mm' => 'mm',
        'volume_m3' => 'm3',
    ];

    /** @var array<string, array{0: float, 1: string}> */
    public const UNIT_PRESETS = [
        'none' => [1.0, ''],
        'g_to_kg' => [0.001, 'kg'],
        'mm_to_cm' => [0.1, 'cm'],
        'cm_to_mm' => [10.0, 'mm'],
        'cm_to_m' => [0.01, 'm'],
        'cm3_to_m3' => [0.000001, 'm3'],
    ];

    /** @var list<AttributeDataType> */
    public const IMPORTABLE_DYNAMIC_DATA_TYPES = [
        AttributeDataType::Text,
        AttributeDataType::LongText,
        AttributeDataType::Number,
        AttributeDataType::Decimal,
        AttributeDataType::Boolean,
        AttributeDataType::Url,
    ];

    public static function storageUnitForCode(string $code): ?string
    {
        return self::STORAGE_UNITS_BY_CODE[$code] ?? null;
    }

    /**
     * @return array{0: float, 1: string}
     */
    public static function conversion(string $unit): array
    {
        return self::UNIT_PRESETS[$unit] ?? self::UNIT_PRESETS['none'];
    }

    public static function isUnitPresetCompatible(string $fieldCode, string $unitPreset): bool
    {
        if ($unitPreset === '' || $unitPreset === 'none') {
            return true;
        }

        $storageUnit = self::storageUnitForCode($fieldCode);
        if ($storageUnit === null) {
            return true;
        }

        [, $resultUnit] = self::conversion($unitPreset);

        return $resultUnit !== '' && $resultUnit === $storageUnit;
    }

    /**
     * @return array{true, bool}|array{false, null}
     */
    public static function parseBoolean(string $value): array
    {
        $normalized = mb_strtolower(trim($value));
        if ($normalized === '') {
            return [false, null];
        }

        $truthy = ['true', '1', 'yes', 'y', "\u{0442}\u{0430}\u{043a}", "\u{0434}\u{0430}", '+'];
        $falsy = ['false', '0', 'no', 'n', "\u{043d}\u{0456}", "\u{043d}\u{0435}\u{0442}", '-'];

        if (in_array($normalized, $truthy, true)) {
            return [true, true];
        }
        if (in_array($normalized, $falsy, true)) {
            return [true, false];
        }

        return [false, null];
    }

    public static function isImportableDynamicDataType(?AttributeDataType $dataType): bool
    {
        if ($dataType === null) {
            return false;
        }

        return in_array($dataType, self::IMPORTABLE_DYNAMIC_DATA_TYPES, true);
    }

    public static function isImportableDynamicDataTypeValue(mixed $dataType): bool
    {
        if ($dataType instanceof AttributeDataType) {
            return self::isImportableDynamicDataType($dataType);
        }

        if (! is_string($dataType) || $dataType === '') {
            return false;
        }

        $enum = AttributeDataType::tryFrom($dataType);

        return $enum !== null && self::isImportableDynamicDataType($enum);
    }

    /**
     * @param  array<int, array<string, mixed>>  $mapping
     * @return array<int, string>
     */
    public static function mappingUnitErrors(array $mapping): array
    {
        $errors = [];
        foreach ($mapping as $column => $definition) {
            $code = (string) ($definition['code'] ?? '');
            $unit = (string) ($definition['unit'] ?? 'none');
            if ($code === '' || $unit === 'none') {
                continue;
            }
            if (! self::isUnitPresetCompatible($code, $unit)) {
                $errors[(int) $column] = $code;
            }
        }

        return $errors;
    }
}
