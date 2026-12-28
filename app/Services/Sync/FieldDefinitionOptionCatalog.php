<?php

namespace App\Services\Sync;

use App\Models\Brand;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Services\Catalog\Brands\BrandFieldPath;
use App\Support\Catalog\Countries;

final class FieldDefinitionOptionCatalog
{
    /**
     * Options of the mapped platform field: Brand entities for the Brand field (keyed by their UUID),
     * the field's own option list otherwise.
     *
     * @return array<string, string> option key => label
     */
    public function optionsForMapping(FieldMapping $mapping, ?string $locale = null): array
    {
        $mapping->loadMissing('fieldBinding.fieldDefinition');

        $binding = $mapping->fieldBinding;
        $definition = $binding?->fieldDefinition;

        if ($binding === null || $definition === null) {
            return [];
        }

        if ($this->isBrandBinding($binding)) {
            return Brand::withoutWorkspaceScope()
                ->where('workspace_id', $mapping->workspace_id)
                ->orderBy('name')
                ->orderBy('id')
                ->pluck('name', 'id')
                ->all();
        }

        if ($binding->storage_path === BrandFieldPath::COUNTRY) {
            // Only countries in use: a list of all of them would ask for decisions nobody needs.
            return array_intersect_key(Countries::options($locale), Brand::withoutWorkspaceScope()->where('workspace_id', $mapping->workspace_id)
                ->whereNotNull('country_code')->distinct()->pluck('country_code', 'country_code')->all());
        }

        $options = [];

        foreach ($this->currentOptionCodes($definition) as $code) {
            $options[$code] = $this->localizedOptionLabel($definition, $code, $locale);
        }

        return $options;
    }

    /** Text of the platform that becomes a choice when the field of the channel is a list. */
    public function hasOptionsOfItsOwn(FieldBinding $binding): bool
    {
        return $this->isBrandBinding($binding) || $binding->storage_path === BrandFieldPath::COUNTRY;
    }

    public function isBrandBinding(FieldBinding $binding): bool
    {
        return $binding->fieldDefinition?->code === 'brand'
            && $binding->storage_path === 'products.brand_id';
    }

    /**
     * @return list<string>
     */
    public function currentOptionCodes(FieldDefinition $definition): array
    {
        $validationRules = $definition->validation_rules;

        if (! is_array($validationRules)) {
            return [];
        }

        $options = $validationRules['options'] ?? [];

        if (! is_array($options)) {
            return [];
        }

        $codes = [];

        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }

            $code = $option['code'] ?? null;

            if (is_string($code) && $code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public function localizedOptionLabel(FieldDefinition $definition, string $code, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $validationRules = $definition->validation_rules;

        if (! is_array($validationRules)) {
            return $code;
        }

        $options = $validationRules['options'] ?? [];

        if (! is_array($options)) {
            return $code;
        }

        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }

            if (($option['code'] ?? null) !== $code) {
                continue;
            }

            $labels = $option['labels'] ?? [];

            if (! is_array($labels)) {
                return $code;
            }

            if (isset($labels[$locale]) && is_string($labels[$locale]) && $labels[$locale] !== '') {
                return $labels[$locale];
            }

            if (isset($labels['uk']) && is_string($labels['uk']) && $labels['uk'] !== '') {
                return $labels['uk'];
            }

            return $code;
        }

        return $code;
    }
}
