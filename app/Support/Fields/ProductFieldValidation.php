<?php

namespace App\Support\Fields;

use App\Rules\ValidGs1Gtin;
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
            'barcode_ean' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_BARCODE_EAN), 'regex:/^\d*$/', new ValidGs1Gtin],
            'meta_title' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_META_TITLE)],
            'meta_description' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_META_DESCRIPTION)],
            'merchant_type' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_MERCHANT_TYPE)],
            'package_type' => ['nullable', 'string', 'max:'.FieldLimits::hard(FieldLimits::CODE_PACKAGE_TYPE)],
            default => throw new \InvalidArgumentException("Unknown product attribute [{$attribute}]."),
        };
    }

    /** @param  array<string, mixed>  $data */
    public static function make(array $data, string $attribute): LaravelValidator
    {
        return Validator::make(
            $data,
            [$attribute => self::rulesFor($attribute)],
        );
    }
}
