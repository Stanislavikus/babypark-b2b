<?php

namespace App\Services\Ai\Attributes;

/** One characteristic to find, as the field matrix of the shop describes it. */
final readonly class AttributeField
{
    /**
     * @param  array<string, string>  $options  code => label, for a field with a list of values
     * @param  string|null  $unit  the unit its numbers stand in, of App\Support\Fields\MeasureUnits
     * @param  float  $tolerance  by how many percent two numbers may differ and still be one value
     */
    public function __construct(
        public string $code,
        public string $label,
        public string $type,
        public bool $required = false,
        public array $options = [],
        public ?string $unit = null,
        public float $tolerance = 0.0,
    ) {}

    public function isNumber(): bool
    {
        return in_array($this->type, ['number', 'decimal', 'money'], true);
    }
}
