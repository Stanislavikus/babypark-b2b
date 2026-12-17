<?php

namespace App\Support\Fields;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;

final class ProductFieldValidation
{
    /** @return array<int, mixed> */
    public static function rulesFor(string $attribute): array
    {
        return match ($attribute) {
            'name' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_NAME)],
            'sku' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_SKU)],
            'barcode_ean' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_BARCODE_EAN), self::barcodeEanRule(null)],
            'meta_title' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_META_TITLE)],
            'meta_description' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_META_DESCRIPTION)],
            'merchant_type' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_MERCHANT_TYPE)],
            'package_type' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_PACKAGE_TYPE)],
            default => throw new \InvalidArgumentException("Unknown product attribute [{$attribute}]."),
        };
    }

    public static function barcodeEanRule(?string $storedBarcode): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($storedBarcode): void {
            self::validateBarcodeEan($value, $storedBarcode, $fail);
        };
    }

    public static function validateBarcodeEan(mixed $value, ?string $storedBarcode, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail(__('products.fields.barcode_ean_format_digits'));

            return;
        }

        if (! preg_match('/^\d+$/', $value)) {
            $fail(__('products.fields.barcode_ean_format_digits'));

            return;
        }

        if (! Gs1Gtin::hasAllowedFormat($value)) {
            $fail(__('products.fields.barcode_ean_format_length'));

            return;
        }

        $unchanged = $storedBarcode !== null && $storedBarcode !== '' && (string) $value === (string) $storedBarcode;

        if ($unchanged) {
            return;
        }

        if (! Gs1Gtin::isValid($value)) {
            $fail(__('products.fields.barcode_ean_checksum_invalid'));
        }
    }

    public static function storedBarcodeNeedsChecksumWarning(?string $storedBarcode): bool
    {
        if ($storedBarcode === null || $storedBarcode === '') {
            return false;
        }

        return Gs1Gtin::hasAllowedFormat($storedBarcode) && ! Gs1Gtin::isValid($storedBarcode);
    }

    /** @param  array<string, mixed>  $data */
    public static function make(array $data, string $attribute, ?string $storedBarcode = null): LaravelValidator
    {
        $rules = self::rulesFor($attribute);

        if ($attribute === 'barcode_ean') {
            $rules = [
                'nullable',
                'string',
                'max:'.FieldLimits::hard(FieldLimits::CODE_BARCODE_EAN),
                self::barcodeEanRule($storedBarcode),
            ];
        }

        return Validator::make(
            $data,
            [$attribute => $rules],
        );
    }
}
