<?php

namespace App\Services\Sources\Categories;

final readonly class SourceCategoryNode
{
    /**
     * @param  array<string, string>  $localizedNames
     */
    public function __construct(
        public string $ref,
        public ?string $parentRef,
        public string $name,
        public array $localizedNames,
        public int $sortOrder,
        public bool $isMissing,
    ) {}
}
