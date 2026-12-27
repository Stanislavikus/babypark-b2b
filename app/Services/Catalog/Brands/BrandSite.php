<?php

namespace App\Services\Catalog\Brands;

/** The first page of a site, read once. */
final readonly class BrandSite
{
    /**
     * @param  list<array{url: string, language: ?string}>  $links  to other sites
     * @param  list<array{url: ?string, svg: ?string}>  $logos  pictures the site itself presents as the logo of the brand, best first
     */
    public function __construct(
        public string $url,
        public BrandAddress $address,
        public string $title,
        public ?string $language,
        public array $links,
        public array $logos,
    ) {}

    public function names(BrandNameMatch $brand): bool
    {
        return $brand->isInHost($this->address->host) || $brand->isInText($this->title);
    }
}
