<?php

namespace App\Services\Ai\Names;

/** What the platform knows about a product before its name is composed. */
final readonly class NameProduct
{
    /** @param list<string> $colors labels of the colour field of its variants */
    public function __construct(
        public string $key,
        public string $name,
        public ?string $brand = null,
        public ?string $model = null,
        public array $colors = [],
        public ?string $sku = null,
        public bool $isManual = false,
    ) {}
}
