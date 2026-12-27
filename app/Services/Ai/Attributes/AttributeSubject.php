<?php

namespace App\Services\Ai\Attributes;

/** What is known about the product before the search. A code is given only when the supplier or the manufacturer gave it. */
final readonly class AttributeSubject
{
    public function __construct(
        public string $name,
        public ?string $brand = null,
        public ?string $barcode = null,
        public ?string $code = null,
        public ?string $kind = null,
        public ?int $productId = null,
        public ?int $brandId = null,
    ) {}

    /** @return array<string, string> */
    public function toPrompt(): array
    {
        return array_filter([
            'name' => $this->name,
            'kind' => $this->kind,
            'brand' => $this->brand,
            'barcode' => $this->barcode,
            'code' => $this->code,
        ], filled(...));
    }
}
