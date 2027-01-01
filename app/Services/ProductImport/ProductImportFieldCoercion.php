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

    private const array EMPTY = ['–', '—', '−', '--', '---', 'n/a', 'n.a.', '#n/a', 'н/д', 'н.д.', '?'];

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

    /** The unit in which the numbers of a column stand: a unit, or the first one of a pair saved in an older profile. */
    public static function sourceUnit(mixed $unit): ?string
    {
        $unit = is_string($unit) ? self::UNIT_PRESETS[$unit][0] ?? $unit : '';

        return MeasureUnits::has($unit) ? $unit : null;
    }

    /** @param array<string, mixed> $definition */
    public static function measureOf(array $definition): ?string
    {
        return $definition['measure'] ?? self::storageUnitForCode((string) ($definition['code'] ?? '')) ?? self::UNIT_PRESETS[$definition['unit'] ?? ''][1] ?? null;
    }

    /**
     * What is written in the cells of one column into one field.
     *
     * @param  array<string, mixed>  $definition  `measure` is the unit of the field, `unit` the one a person has chosen for the file, `heading` the one of the heading; false when it is of another measure or the unit of the field is not known
     * @return array{value: mixed, reason: string|null} a reason instead of a value; neither for an empty cell
     */
    public static function read(string $raw, array $definition, string $separator): array
    {
        $type = (string) ($definition['data_type'] ?? '');
        if (str_contains($raw, PackedColumns::CONFLICT)) {
            $values = [];
            foreach (explode(PackedColumns::CONFLICT, $raw) as $part) {
                $read = self::read($part, $definition, $separator);
                if ($read['reason'] !== null) {
                    return $read;
                }
                $values[self::same($read['value'])] = $read['value'];
            }

            return count($values) === 1 ? ['value' => reset($values), 'reason' => null] : ['value' => null, 'reason' => 'conflict'];
        }
        $raw = trim($raw);
        if (self::isEmpty($raw, $type)) {
            return ['value' => null, 'reason' => null];
        }
        if ($type === 'boolean') {
            [$isParsed, $value] = self::parseBoolean($raw);

            return ['value' => $value, 'reason' => $isParsed ? null : 'boolean'];
        }
        $isNumber = in_array($type, ['decimal', 'integer', 'number', 'float'], true);
        $chosen = self::sourceUnit($definition['unit'] ?? null);
        $measure = self::measureOf($definition);
        if (! $isNumber && $chosen === null) {
            return ['value' => $raw, 'reason' => null];
        }

        $number = self::decimal($raw, $separator);
        $unit = $chosen ?? $definition['heading'] ?? null;
        if ($number === null && is_string($measure) && preg_match('/^(-?\d[\d\s.,\x{00A0}\x{202F}]*?)[\s\x{00A0}\x{202F}]*([^\d\s.,].*)$/us', $raw, $parts) === 1) {
            $number = self::decimal($parts[1], $separator);
            $own = $number === null ? null : MeasureUnits::only($parts[2], $measure);
            if ($number !== null && ! is_string($own)) {
                return ['value' => null, 'reason' => $own === false ? 'unit' : 'words'];
            }
            // The unit beside the number says more than the heading, unless the heading measures something else.
            $unit = $unit === false ? false : $own;
        }
        if ($number === null && $measure === null && preg_match('/^(-?\d[\d\s.,\x{00A0}\x{202F}]*?)[\s\x{00A0}\x{202F}]*([^\d\s.,].*)$/us', $raw, $parts) === 1) {
            if (MeasureUnits::isStated($parts[2])) {
                return ['value' => null, 'reason' => 'field_unit'];
            }
            $number = is_string(MeasureUnits::only($parts[2], 'pcs') ?: MeasureUnits::only($parts[2], 'deg') ?: MeasureUnits::only($parts[2], 'percent')) ? self::decimal($parts[1], $separator) : null;
        }
        if ($number === null) {
            return ['value' => null, 'reason' => 'number'];
        }
        if ($measure === null && ($definition['heading'] ?? null) === false) {
            return ['value' => null, 'reason' => 'field_unit'];
        }
        if (is_string($measure)) {
            // «1,250 кг» may be a little more than one kilogram or more than a ton.
            if (preg_match('/^-?\d{1,3}['.($separator === ',' ? '.' : ',').']\d{3}(?!\d|[.,])/u', $raw) === 1) {
                return ['value' => null, 'reason' => 'separator'];
            }
            if ($unit === false || $unit === null) {
                return ['value' => null, 'reason' => $unit === false ? 'unit' : 'no_unit'];
            }
            $converted = MeasureUnits::convert((float) $number, $unit, $measure);
            if ($converted === null) {
                return ['value' => null, 'reason' => 'unit'];
            }
            $number = $unit === $measure ? $number : rtrim(rtrim(number_format($converted, 6, '.', ''), '0'), '.');
        }
        if (in_array($type, ['integer', 'number'], true)) {
            return floor((float) $number) === (float) $number ? ['value' => (int) $number, 'reason' => null] : ['value' => null, 'reason' => 'fraction'];
        }

        return ['value' => $number, 'reason' => null];
    }

    /** One value has one spelling, whatever row it stands in. */
    public static function same(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_numeric($value) => sprintf('%.12g', (float) $value),
            default => trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', mb_strtolower((string) $value))),
        };
    }

    /** Suppliers put a dash or «n/a» where they know nothing. A minus means «no» in a field that is answered with yes or no. */
    public static function isEmpty(string $raw, string $type = ''): bool
    {
        return $raw === '' || ($raw === '-' && $type !== 'boolean') || in_array(mb_strtolower($raw), self::EMPTY, true);
    }

    public static function decimal(string $value, string $separator): ?string
    {
        $value = preg_replace('/[\x{00A0}\s]+/u', '', trim($value)) ?? '';
        if ($value === '' || preg_match('/[^0-9,.\-]/u', $value) || substr_count($value, '-') > 1 || (str_contains($value, '-') && ! str_starts_with($value, '-'))) {
            return null;
        }
        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '-');
        if ($separator === ',') {
            if (str_contains($unsigned, ',') && str_contains($unsigned, '.')) {
                [$whole, $fraction] = explode(',', $unsigned, 2);
                if (! preg_match('/^\d{1,3}(?:\.\d{3})+$/', $whole) || ! preg_match('/^\d+$/', $fraction)) {
                    return null;
                }
                $unsigned = str_replace('.', '', $whole).'.'.$fraction;
            } elseif (str_contains($unsigned, ',')) {
                if (substr_count($unsigned, ',') !== 1) {
                    return null;
                }
                [$whole, $fraction] = explode(',', $unsigned, 2);
                if (! preg_match('/^\d+$/', $whole) || ! preg_match('/^\d+$/', $fraction)) {
                    return null;
                }
                $unsigned = $whole.'.'.$fraction;
            } elseif (str_contains($unsigned, '.')) {
                if (! preg_match('/^\d{1,3}(?:\.\d{3})+$/', $unsigned)) {
                    return null;
                }
                $unsigned = str_replace('.', '', $unsigned);
            }
        } else {
            if (str_contains($unsigned, '.') && str_contains($unsigned, ',')) {
                [$whole, $fraction] = explode('.', $unsigned, 2);
                if (! preg_match('/^\d{1,3}(?:,\d{3})+$/', $whole) || ! preg_match('/^\d+$/', $fraction)) {
                    return null;
                }
                $unsigned = str_replace(',', '', $whole).'.'.$fraction;
            } elseif (str_contains($unsigned, ',')) {
                if (! preg_match('/^\d{1,3}(?:,\d{3})+$/', $unsigned)) {
                    return null;
                }
                $unsigned = str_replace(',', '', $unsigned);
            } elseif (substr_count($unsigned, '.') > 1) {
                return null;
            }
        }
        $normalized = ($negative ? '-' : '').$unsigned;

        return preg_match('/^-?\d+(?:\.\d+)?$/', $normalized) ? $normalized : null;
    }

    /**
     * @return array{0: float, 1: string}
     */
    public static function conversion(string $unit): array
    {
        [$from, $to] = self::UNIT_PRESETS[$unit] ?? (MeasureUnits::has($unit) ? [$unit, $unit] : ['', '']);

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

        [$from, $resultUnit] = self::UNIT_PRESETS[$unitPreset] ?? [$unitPreset, $storageUnit];

        return $resultUnit === $storageUnit && MeasureUnits::has($from) && MeasureUnits::isConvertible($from, $storageUnit);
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
