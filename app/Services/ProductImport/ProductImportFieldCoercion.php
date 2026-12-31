<?php

namespace App\Services\ProductImport;

use App\Enums\AttributeDataType;
use App\Support\Fields\MeasureUnits;

final class ProductImportFieldCoercion
{
    /** @var array<string, array{0: string, 1: string}> from which unit to which one */
    private const UNIT_PRESETS = [
        'g_to_kg' => ['g', 'kg'],
        'mm_to_cm' => ['mm', 'cm'],
        'cm_to_mm' => ['cm', 'mm'],
        'cm_to_m' => ['cm', 'm'],
        'cm3_to_m3' => ['cm3', 'm3'],
    ];

    /** @var list<AttributeDataType> */
    public const IMPORTABLE_DYNAMIC_DATA_TYPES = [
        AttributeDataType::Text,
        AttributeDataType::LongText,
        AttributeDataType::Number,
        AttributeDataType::Decimal,
        AttributeDataType::Boolean,
        AttributeDataType::Url,
        AttributeDataType::Select,
        AttributeDataType::MultiSelect,
    ];

    public static function storageUnitForCode(string $code): ?string
    {
        return MeasureUnits::OF_COLUMNS[$code] ?? null;
    }

    /**
     * @return array{0: float, 1: string}
     */
    public static function conversion(string $unit): array
    {
        [$from, $to] = self::UNIT_PRESETS[$unit] ?? ['', ''];

        return [MeasureUnits::convert(1.0, $from, $to) ?? 1.0, $to];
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
