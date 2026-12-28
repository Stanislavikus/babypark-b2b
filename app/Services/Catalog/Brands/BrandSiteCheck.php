<?php

namespace App\Services\Catalog\Brands;

/** Whether an opened site offers the kind of goods this brand has in the catalogue. */
final readonly class BrandSiteCheck
{
    /**
     * @param  ?bool  $fits  null: the page does not tell or was not checked
     * @param  list<int>  $categoryIds  categories of the platform this site covers
     */
    public function __construct(public ?bool $fits = null, public ?string $note = null, public array $categoryIds = []) {}
}
