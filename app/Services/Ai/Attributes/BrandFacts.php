<?php

namespace App\Services\Ai\Attributes;

use App\Models\Brand;
use App\Models\FieldDefinition;
use App\Services\Catalog\Brands\BrandFieldPath;
use App\Support\Catalog\Countries;

/**
 * Characteristics that are a fact about the brand and not about the product. The card of the brand owns the fact (ADR-110),
 * so no shop proves it. Such a field is known by its name: it has the words of the field of the platform, «Brand: Country».
 */
final class BrandFacts
{
    /** Words are compared by their beginning, because they are declined. */
    private const int STEM = 4;

    public function __construct(private readonly ValueMatcher $matcher) {}

    /**
     * @param  list<AttributeField>  $fields
     * @return array<string, ?string> code of the field => value from the card of the brand, null when the card has none
     */
    public function of(string $workspaceId, ?string $brandId, array $fields): array
    {
        $names = FieldDefinition::withoutGlobalScopes()->whereNull('workspace_id')
            ->whereHas('fieldBindings', static fn ($binding) => $binding->withoutGlobalScopes()->where('storage_path', BrandFieldPath::COUNTRY))
            ->first()?->localized_labels ?? [];
        $fields = array_filter($fields, static fn (AttributeField $field): bool => array_any($names, static fn (string $name): bool => array_diff(self::stems($name), self::stems($field->label)) === []));
        if ($fields === []) {
            return [];
        }
        $country = $brandId === null ? null : Brand::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereKey($brandId)->value('country_code');

        return array_map(
            fn (AttributeField $field): ?string => $country === null ? null : $this->matcher->match($field, (string) Countries::name($country, 'en')),
            array_column($fields, null, 'code'),
        );
    }

    /** @return list<string> */
    private static function stems(string $text): array
    {
        return array_map(static fn (string $word): string => mb_substr($word, 0, self::STEM), explode(' ', ValueMatcher::words($text)));
    }
}
