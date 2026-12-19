<?php

namespace App\Support\Fields;

final class FieldDefinitionTitleNormalizer
{
    public static function normalize(string $value): string
    {
        $value = trim($value);
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $value = $normalized;
            }
        }
        $value = mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');

        return preg_replace('/[\p{P}\p{Z}\s]+/u', '', $value) ?? '';
    }
}
