<?php

namespace App\Services\Ai\Attributes;

/**
 * Looks once more, by code, at pages that are already open: a model reads one language or one part of a long manual and leaves
 * out that the page states both ends of a range others have found. It proposes no new value. Both ends must stand together
 * in one range and be values already found, one for the field of the lower end and one for the field of the upper end; what the
 * place says besides is checked like any other quote, and it has to name what the range is one of.
 */
final class StatedRanges
{
    /** «40 – 83 cm», «0 months to 4 years», «from 9 to 18 kg». */
    private const string RANGE = '/(?<![\p{L}\d.,–—-])\d+(?:[.,]\d+)?\s*(?:\p{L}{1,8}\.?\s*)?(?:[–—‑‐-]|\.{2,3}|…|to|до|bis|do|à|a|tot)\s*\d+(?:[.,]\d+)?\s*\p{L}{1,9}/iu';

    /** So many places of one page are looked at. */
    private const int PLACES = 300;

    public function __construct(private readonly EvidenceReader $reader) {}

    /**
     * @param  list<AttributeField>  $fields
     * @param  array<string, AttributeFinding>  $findings
     * @param  array<string, string>  $pages  address => text of pages about the product itself
     * @return list<array{field: string, value: string, url: string, quote: string, laboratory: string}> what no model has reported from that page
     */
    public function missed(array $fields, array $findings, array $pages): array
    {
        $missed = [];
        foreach (self::pairs($fields) as $pair) {
            $values = $known = [];
            foreach ($pair as $field) {
                foreach ($findings[$field->code]->candidates ?? [] as $candidate) {
                    if ($candidate['sites'] !== []) {
                        $values[$field->code][] = (string) $candidate['value'];
                    }
                    foreach ($candidate['sources'] as $source) {
                        $known[$field->code.'|'.$source['url']] = true;
                    }
                }
            }
            if (count($values) < 2) {
                continue;
            }
            foreach ($pages as $url => $text) {
                $open = array_filter($pair, static fn (AttributeField $field): bool => ! isset($known[$field->code.'|'.$url]));
                $stated = $open === [] ? [] : $this->stated($pair, $values, $text);
                foreach ($open as $end => $field) {
                    if (isset($stated[$end])) {
                        $missed[] = ['field' => $field->code, 'value' => $stated[$end][0], 'url' => $url, 'quote' => $stated[$end][1], 'laboratory' => ''];
                    }
                }
            }
        }

        return $missed;
    }

    /**
     * The one range of the page made of values already found; two different ones say that the page speaks of several ways to use it.
     *
     * @param  array<string, AttributeField>  $pair
     * @param  array<string, list<string>>  $values
     * @return array<string, array{string, string}> end => value and the words of the page
     */
    private function stated(array $pair, array $values, string $text): array
    {
        preg_match_all(self::RANGE, $text, $found);
        $ranges = [];
        foreach (array_slice(array_unique($found[0]), 0, self::PLACES) as $quote) {
            if (str_contains($quote, "\n")) {
                continue;
            }
            $ends = [];
            foreach ($pair as $end => $field) {
                $value = array_find($values[$field->code], fn (string $value): bool => $this->reader->objection($field, $value, $quote, $text) === null);
                if ($value === null) {
                    continue 2;
                }
                $ends[$end] = [$value, $quote];
            }
            $ranges[$ends[NumberMeaning::LEAST][0].'|'.$ends[NumberMeaning::MOST][0]] ??= $ends;
        }

        if (count($ranges) !== 1) {
            return [];
        }
        // «Adjustable width: 40 – 83 cm» is no height, though both ends are the same. The name stands before the range or after it.
        $range = reset($ranges);
        $isNamed = array_any($range, fn (array $stated, string $end): bool => $pair[$end]->rangeOf !== [] && $this->reader->namesPart($pair[$end]->namedAsRange(), $stated[0], $stated[1], $text));

        return $isNamed ? $range : [];
    }

    /**
     * Fields that keep the two ends of one thing: the same name but for the word of the end.
     *
     * @param  list<AttributeField>  $fields
     * @return list<array<string, AttributeField>> end => field
     */
    private static function pairs(array $fields): array
    {
        $pairs = [];
        foreach ($fields as $field) {
            $end = $field->isNumber() && $field->options === [] && $field->unit !== null ? NumberMeaning::limit($field) : null;
            if ($end !== null) {
                $pairs[NumberMeaning::withoutEnd($field)][$end][] = $field;
            }
        }

        return array_values(array_map(
            static fn (array $pair): array => array_map(static fn (array $fields): AttributeField => $fields[0], $pair),
            array_filter($pairs, static fn (array $pair): bool => count($pair) === 2 && array_all($pair, static fn (array $fields): bool => count($fields) === 1)),
        ));
    }
}
