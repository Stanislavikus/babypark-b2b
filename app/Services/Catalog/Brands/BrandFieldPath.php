<?php

namespace App\Services\Catalog\Brands;

use App\Models\FieldBinding;

/** Where platform fields that belong to the brand of a product are read. They are read only: their owner is the brand. */
final class BrandFieldPath
{
    public const string COUNTRY = 'brands.country_code';

    public const string WEBSITE = 'brands.website_url';

    /** The site of the category of the product, or the common one. */
    public const string PRODUCT_WEBSITE = 'brand_sources.for_buyers';

    public const array DATA = [self::COUNTRY, self::WEBSITE, self::PRODUCT_WEBSITE];

    public static function isBrandData(FieldBinding $binding): bool
    {
        return in_array($binding->storage_path, self::DATA, true);
    }
}
