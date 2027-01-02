<?php

namespace App\Services\Catalog\Preparation;

/** What can be filled in one product. Null and an empty list mean that there is nothing certain to fill. */
final readonly class PreparationPlan
{
    /**
     * @param  array<string, string>  $names  language => composed name
     * @param  array<string, array<string, mixed>>  $fields  characteristics, see PreparedFieldValues
     * @param  array{key: string, basis: array<string, mixed>}|null  $categoryGround  see CategoryByName::ground()
     */
    public function __construct(
        public int $productId,
        public string $original,
        public ?string $type,
        public ?int $categoryId,
        public ?string $brandId,
        public array $names,
        public array $fields = [],
        public ?array $categoryGround = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->categoryId === null && $this->brandId === null && $this->names === [] && $this->fields === [];
    }
}
