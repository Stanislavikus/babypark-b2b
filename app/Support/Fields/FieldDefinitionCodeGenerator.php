<?php

namespace App\Support\Fields;

use App\Enums\AttributeScope;
use Illuminate\Support\Str;

final class FieldDefinitionCodeGenerator
{
    public static function suggestFromUkTitle(string $ukTitle, AttributeScope $scope): string
    {
        $slug = Str::slug(trim($ukTitle), '_', 'uk');
        $slug = preg_replace('/[^a-z0-9_]+/', '_', strtolower($slug)) ?? '';
        $slug = trim($slug, '_');

        if ($scope === AttributeScope::WorkspaceCustom) {
            $slug = preg_replace('/^c_/', '', $slug) ?? $slug;
            if ($slug === '') {
                $slug = 'field';
            }

            return 'c_'.$slug;
        }

        if ($slug === '' || ! preg_match('/^[a-z]/', $slug)) {
            $slug = 'field_'.$slug;
        }

        return $slug;
    }
}
