<?php

namespace App\Services\Ai\Names;

/** A supplier name taken apart into fields. */
final readonly class NameFacts
{
    /**
     * @param  array<string, mixed>|null  $type  dictionary row
     * @param  string|null  $originalColor  colour as the supplier wrote it
     * @param  array<string, mixed>|null  $color  dictionary row of that colour, null when it is unknown
     * @param  list<array<string, string>>  $tail  language => text
     * @param  list<string>  $extra  words no rule could place
     */
    public function __construct(
        public ?array $type,
        public string $firstWord,
        public ?string $brand,
        public ?string $model,
        public ?string $originalColor,
        public ?array $color,
        public array $tail,
        public array $extra,
    ) {}
}
