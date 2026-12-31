<?php

namespace App\Services\Ai\Attributes;

/** One characteristic to find, as the field matrix of the shop describes it. */
final readonly class AttributeField
{
    /**
     * @param  array<string, string>  $options  code => label, for a field with a list of values
     * @param  string|null  $unit  the unit its numbers stand in, of App\Support\Fields\MeasureUnits
     * @param  float  $tolerance  by how many percent two numbers may differ and still be one value
     * @param  bool  $safety  wrong is dangerous here: only what nobody contradicts is taken
     * @param  list<string>  $otherMeasures  words that say a number beside them measures something else: «with the carrycot»
     */
    public function __construct(
        public string $code,
        public string $label,
        public string $type,
        public bool $required = false,
        public array $options = [],
        public ?string $unit = null,
        public float $tolerance = 0.0,
        public bool $safety = false,
        public array $otherMeasures = [],
    ) {}

    /** A list of «yes» and «no»: the code of one of the two answers, or null when the field is another one. */
    public function answer(string $answer): ?string
    {
        $codes = [];
        foreach ($this->options as $code => $label) {
            foreach (['yes', 'no'] as $word) {
                if (EvidenceReader::is($word, $label)) {
                    $codes[$word] = (string) $code;
                }
            }
        }

        return count($codes) === 2 && count($this->options) === 2 ? $codes[$answer] : null;
    }

    public function isNumber(): bool
    {
        return in_array($this->type, ['number', 'decimal', 'money'], true);
    }
}
