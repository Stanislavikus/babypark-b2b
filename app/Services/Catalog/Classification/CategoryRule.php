<?php

namespace App\Services\Catalog\Classification;

final readonly class CategoryRule
{
    public function __construct(public string $id, public int $version) {}
}
