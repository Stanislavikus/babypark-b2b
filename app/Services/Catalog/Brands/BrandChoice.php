<?php

namespace App\Services\Catalog\Brands;

/** What a person has chosen of the found data. Only this is written; what is not named here stays as it was. */
final readonly class BrandChoice
{
    /**
     * @param  ?string  $commonSiteId  address that becomes the site of the brand for all categories
     * @param  array<string, list<int>>  $categorySites  address => categories it serves
     * @param  list<string>  $regionalSites  addresses the site links to, used only for characteristics
     * @param  bool  $refusesRest  the other proposals of the same kind were seen and not chosen
     */
    public function __construct(
        public bool $country = false,
        public ?string $commonSiteId = null,
        public array $categorySites = [],
        public array $regionalSites = [],
        public bool $takesFacts = false,
        public ?string $logoId = null,
        public bool $refusesRest = false,
    ) {}
}
