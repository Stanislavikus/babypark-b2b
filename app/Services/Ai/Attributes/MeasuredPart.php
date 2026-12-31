<?php

namespace App\Services\Ai\Attributes;

use App\Support\Fields\MeasureUnits;

/**
 * Which part of a product a size or a weight belongs to. «Ширина шасі» is not proven by the width of the wheelbase, of the
 * outermost points or of the whole product: the unit is right and the thing is another one. A number whose page does not name the
 * part confirms nothing, but it still contradicts another number.
 */
final class MeasuredPart
{
    /** Parts have their own sizes and weights; a time, a power or a speed is one of the whole product. */
    private const array FAMILIES = ['length', 'mass', 'area', 'volume'];

    /**
     * The name of the measured part in every language of the labels, empty when the field is about the product itself. An end of a
     * range («Максимальна вага дитини») is told from other numbers by the end, see NumberMeaning.
     *
     * @param  array<string, string>  $labels  language => name of the field
     * @param  list<string>  $products  names of the product type in any language
     * @return list<string>
     */
    public static function names(array $labels, ?string $unit, array $products): array
    {
        if ($unit === null || ! in_array(MeasureUnits::family($unit), self::FAMILIES, true)) {
            return [];
        }
        $names = [];
        foreach ($labels as $label) {
            if (NumberMeaning::limit(new AttributeField('', $label, 'decimal', unit: $unit)) !== null) {
                return [];
            }
            $words = self::own($label, $products);
            // A label of the whole thing in one language does not hide the part another one names.
            if (count($words) > 1) {
                $names[] = implode(' ', $words);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * What an end of a range is an end of: «Вага_від (кг)» is one of «вага».
     *
     * @param  array<string, string>  $labels
     * @param  list<string>  $products
     * @return list<string>
     */
    public static function ofRange(array $labels, ?string $unit, array $products): array
    {
        $names = [];
        foreach ($labels as $label) {
            $pieces = preg_split('/\s+[-–—]\s+/u', $label) ?: [$label];
            $field = new AttributeField('', (string) array_pop($pieces), 'decimal', unit: $unit);
            if (NumberMeaning::limit($field) !== null) {
                $names[] = implode(' ', self::own(NumberMeaning::withoutEnd($field), [...$products, ...$pieces]));
            }
        }

        return array_values(array_unique(array_filter($names)));
    }

    /**
     * The words of a label without those of the product, of the whole thing and without small ones.
     *
     * @param  list<string>  $products
     * @return list<string>
     */
    private static function own(string $label, array $products): array
    {
        // «Strollers - Chassis width, cm»: the group before the dash names the product.
        $pieces = preg_split('/\s+[-–—]\s+/u', $label) ?: [$label];
        $own = (string) preg_replace('/\([^()]*\)|,[^,]*$/u', '', (string) array_pop($pieces));
        preg_match_all('/\p{L}{3,}/u', $own, $words);
        $about = implode(' ', [...$pieces, ...$products]);

        return array_values(array_filter($words[0], static fn (string $word): bool => ! DenialReader::names($word, $about) && ! NumberMeaning::isWhole($word) && ! NumberMeaning::isSmall($word)));
    }
}
