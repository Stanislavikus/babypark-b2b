<?php

namespace App\Services\Ai\Names;

/**
 * A supplier name taken apart into structured data. It knows nothing about the rule of a name, so descriptions, attributes
 * and filters can use the same result.
 */
final readonly class NameFacts
{
    /**
     * @param  array<string, mixed>|null  $type  dictionary row
     * @param  string|null  $originalColor  colour as the supplier wrote it
     * @param  array<string, mixed>|null  $color  dictionary row of that colour, null when it is unknown
     * @param  list<array<string, string>>  $tail  language => text
     * @param  list<string>  $extra  words no rule could place
     * @param  list<array<string, mixed>>  $values  words of the shop dictionary found in the name, with their field
     * @param  list<string>  $removed  notes of the supplier
     * @param  bool  $isModelClear  false when the model may still hold a colour: good for a name, not for the field of the model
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
        public array $values = [],
        public array $removed = [],
        public bool $isModelClear = true,
    ) {}

    /** The same name with another border between the model and the colour, which is no colour of the dictionary; null joins them. */
    public function withModel(string $model, ?string $originalColor): self
    {
        return new self(...[...get_object_vars($this), 'model' => $model, 'originalColor' => $originalColor, 'color' => null, 'isModelClear' => $originalColor !== null]);
    }

    public function withUnclearModel(): self
    {
        return new self(...[...get_object_vars($this), 'isModelClear' => false]);
    }
}
