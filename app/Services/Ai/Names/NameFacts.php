<?php

namespace App\Services\Ai\Names;

/** A supplier name taken apart into fields. */
final readonly class NameFacts
{
    /**
     * @param  array<string, mixed>|null  $type  dictionary row
     * @param  array<string, mixed>|null  $color  dictionary row
     * @param  list<array<string, string>>  $tail  language => text
     * @param  list<string>  $extra  words no rule could place
     */
    public function __construct(
        public ?array $type,
        public string $firstWord,
        public ?string $brand,
        public ?string $model,
        public ?array $color,
        public array $tail,
        public array $extra,
    ) {}
}
