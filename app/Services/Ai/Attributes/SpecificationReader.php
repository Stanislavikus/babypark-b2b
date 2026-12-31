<?php

namespace App\Services\Ai\Attributes;

/**
 * Reads the table of characteristics of a page by code (ADR-108): a line «name: value» whose name is the name of the field or
 * was proven to mean it. Costs nothing and reads every opened page of the product, also those a model is not given. What it
 * reads is an observation like that of a model and is checked in the same way.
 */
final class SpecificationReader
{
    public function __construct(private readonly ValueMatcher $matcher, private readonly EvidenceReader $evidence = new EvidenceReader) {}

    /**
     * @param  list<AttributeField>  $fields
     * @param  array<string, FieldPassport>  $passports
     * @param  array<string, string>  $texts  address => text of a page about the product itself
     * @return list<array{field: string, value: string, url: string, quote: string, laboratory: string}>
     */
    public function read(array $fields, array $passports, array $texts, SpecificationWords $words): array
    {
        $byCode = array_column($fields, null, 'code');
        $own = [];
        foreach ($fields as $field) {
            foreach (self::names($field, $passports[$field->code] ?? null) as $name) {
                $own[$name][$field->code] = ['only'];
            }
        }
        $stated = [];
        foreach ($texts as $url => $text) {
            foreach (explode("\n", $text) as $line) {
                foreach (SpecificationWords::lines($line) as [$name, $value]) {
                    foreach ($words->of($name) + ($own[$name] ?? []) as $code => $places) {
                        $read = isset($byCode[$code]) ? $this->value($byCode[$code], $line, $value, $places, $words) : null;
                        if ($read !== null) {
                            $stated["{$code} {$read} {$url}"] = ['field' => $code, 'value' => $read, 'url' => $url, 'quote' => trim($line), 'laboratory' => ''];
                        }
                    }
                }
            }
        }

        return array_values($stated);
    }

    /** @param list<string> $places */
    private function value(AttributeField $field, string $line, string $value, array $places, SpecificationWords $words): ?string
    {
        if ($field->isNumber() && $field->options === []) {
            $numbers = $this->evidence->numbersOf($field, $line);

            return match (true) {
                count($numbers) === 1 => $places === ['first'] || $places === ['last'] || count($places) > 1 && ! in_array('only', $places, true) ? null : (string) $numbers[0],
                count($numbers) === 2 && in_array('first', $places, true) && ! in_array('last', $places, true) => (string) $numbers[0],
                count($numbers) === 2 && in_array('last', $places, true) && ! in_array('first', $places, true) => (string) $numbers[1],
                default => null,
            };
        }
        $code = $this->matcher->match($field, $value);
        if ($code !== null) {
            return $field->options[$code] ?? $value;
        }
        if ($field->options === []) {
            return null;
        }
        $meaning = $words->meaning($field->code, $value);
        if ($meaning !== null) {
            return $meaning;
        }
        // «Так, до 3 кг» answers a question of yes or no.
        foreach (['yes', 'no'] as $answer) {
            if (preg_match('/^(?:'.EvidenceReader::word($answer).')(?![\p{L}\d])/iu', $value) === 1) {
                return array_find($field->options, static fn (string $label): bool => EvidenceReader::is($answer, $label));
            }
        }

        return null;
    }

    /** @return list<string> how the shop and the passport name the field; «Коляски - Вага, кг» is also «Вага» */
    private static function names(AttributeField $field, ?FieldPassport $passport): array
    {
        $names = [$field->label, ...preg_split('/[;,]/', $passport->words ?? '') ?: []];
        $parts = preg_split('/\s[-–—]\s/u', $field->label) ?: [];
        if (count($parts) > 1) {
            $names[] = end($parts);
            $names[] = explode(',', end($parts))[0];
        }

        return array_values(array_unique(array_filter(array_map(ValueMatcher::words(...), $names), static fn (string $name): bool => mb_strlen($name) > 3)));
    }
}
