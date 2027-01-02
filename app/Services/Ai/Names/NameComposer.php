<?php

namespace App\Services\Ai\Names;

use App\Enums\AiNameBlock;
use App\Enums\AiNameProblem;
use App\Enums\AiNameSeparator;
use App\Enums\AiNameWordKind;
use Illuminate\Support\Str;

/** Composes a product name in every language by the rule of its type. No AI: what is unknown is reported, not invented. */
final class NameComposer
{
    private const QUOTES = ['uk' => ['«', '»'], 'ru' => ['«', '»'], 'de' => ['„', '“']];

    private readonly NameParser $parser;

    private readonly WordList $values;

    private readonly SiblingModels $siblings;

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $brands  brands the shop already has
     * @param  list<NameProduct>  $neighbours  other products of the shop: they show where a model ends and its colour begins
     */
    public function __construct(private readonly array $settings, array $brands = [], private readonly array $neighbours = [])
    {
        $this->parser = new NameParser($settings, $brands);
        $this->siblings = SiblingModels::read($this->parser, $neighbours);
        $this->values = new WordList(array_values(array_filter(
            $settings['values'],
            static fn (array $row): bool => $row['kind'] !== AiNameWordKind::Service->value,
        )));
    }

    /** @return list<NameResult> names of the other products, to find equal ones */
    public function neighbours(): array
    {
        return array_map($this->compose(...), $this->neighbours);
    }

    public function compose(NameProduct $product): NameResult
    {
        $original = $product->original();
        $parsed = $this->parser->parse((string) $original, $product, $this->knownValues($product));
        $facts = $this->siblings->settle($parsed, $product);
        if ($original === null) {
            return new NameResult($product, $facts, array_fill_keys(NameSettings::languages(), null), [['problem' => AiNameProblem::NoSource, 'detail' => '']]);
        }
        $problems = [];
        // A remark about some languages does not hold the name in the others.
        $report = static function (AiNameProblem $problem, string $detail = '', array $locales = []) use (&$problems): void {
            $problems[] = ['problem' => $problem, 'detail' => $detail, ...($locales === [] ? [] : ['locales' => $locales])];
        };

        $brand = filled($product->brand) ? $product->brand : $facts->brand;
        $model = filled($product->model) ? $product->model : $facts->model;
        // Several colours belong to variants, not to the name of the whole product.
        $severalColors = (! $product->isVariant && isset($product->axes['color'])) || isset($product->differing['color']) || count($product->colors) > 1;
        $label = count($product->colors) === 1 ? $product->colors[0] : null;
        $fieldColor = $label === null ? null : $this->parser->color($label);
        // The colour field takes part only when the shop says it can be relied on, or when it tells one variant from another.
        $isAxis = $product->isVariant && isset($product->axes['color']);
        $trusted = $this->settings['trust_color_field'] || $isAxis;
        // The words of a colour stayed in the model, so the name already has them.
        $isJoined = $parsed->originalColor !== null && $facts->originalColor === null;
        if ($isJoined && ($severalColors || $isAxis)) {
            // The colour of one variant does not belong to the name of the others.
            $facts = $parsed->withUnclearModel();
            $model = $facts->model;
            $isJoined = false;
        }
        $read = $isJoined ? $parsed : $facts;
        $color = $facts->color;
        $ownColor = $facts->originalColor;
        if ($severalColors) {
            $color = $ownColor = null;
        } elseif ($isAxis || ($trusted && $ownColor === null && ! $isJoined)) {
            $color = $fieldColor;
            $ownColor = $label;
        }
        // A commercial name in Latin letters is the same in every language.
        $keepsSpelling = $ownColor !== null && ! self::isCyrillic($ownColor);
        $differs = ! $isAxis && $read->color !== null && $label !== null && self::filterColor($read->color) !== self::filterColor($fieldColor);

        $orders = NameSettings::ordersFor($this->settings, $facts->type['id'] ?? null);
        $used = array_values(array_unique(array_merge(...array_values($orders))));
        [$fields, $extra] = $this->described($product, $facts, $used);
        // Free words keep the order of the supplier.
        $place = static fn (NameField $field): int => (int) mb_stripos(str_replace(['’', 'ʼ', '`', '‘'], "'", $original), $field->text);
        usort($extra, static fn (NameField $a, NameField $b): int => $place($a) <=> $place($b));
        $has = [
            'type' => $facts->type !== null,
            'brand' => $brand !== null,
            'model' => $model !== null,
            'color' => $color !== null || $ownColor !== null || $isJoined,
            'tail' => $facts->tail !== [],
            'sku' => filled($product->sku),
        ];
        $unchosen = $outside = [];
        // What differs without being a choice of the buyer is in no name, and a person has to know it.
        foreach ($product->isVariant ? [] : array_keys($product->differing) as $code) {
            if (in_array($code === 'color' ? $code : AiNameBlock::FIELD.$code, $used, true)) {
                $unchosen[] = $code;
            }
        }
        foreach (array_keys($product->axes) as $code) {
            $block = $code === 'color' ? $code : AiNameBlock::FIELD.$code;
            if (! in_array($block, $used, true)) {
                $outside[] = $code;
            } elseif ($product->isVariant && ! ($code === 'color' ? $has['color'] : isset($fields[$code]))) {
                // Without the value it is chosen by, a variant has no name of its own.
                $report(AiNameProblem::NoField, $code);
            }
        }
        // A part the rule of this type does not use is not asked for.
        foreach (array_intersect($this->settings['required'], $used) as $block) {
            $code = AiNameBlock::fieldCode($block);
            if ($code !== null) {
                // What differs between variants is in their names, not in the common one.
                if (! isset($fields[$code]) && ! isset($product->axes[$code]) && ! isset($product->differing[$code])) {
                    $report(AiNameProblem::NoField, $code);
                }
            } elseif (! $has[$block] && ! ($block === 'model' && ($facts->type['without_model'] ?? false)) && ! ($block === 'color' && $severalColors)) {
                $report(AiNameProblem::missing(AiNameBlock::from($block)), $block === 'type' ? $facts->firstWord : '');
            }
        }
        if (in_array('color', $used, true)) {
            if ($trusted && $differs) {
                $report(AiNameProblem::ColorConflict, $read->originalColor.' / '.$label);
            } elseif ($color === null && $ownColor !== null && ! $keepsSpelling) {
                $report(AiNameProblem::ColorUntranslated, $ownColor);
            }
        }
        $blocked = $problems !== [];
        if (in_array('color', $used, true)) {
            if ($color === null && $keepsSpelling) {
                $report(self::isNameOfColor($ownColor) ? AiNameProblem::ColorKept : AiNameProblem::ColorUnknown, $ownColor);
            }
            if (! $trusted && $label !== null && $read->originalColor === null) {
                $report(AiNameProblem::ColorUnconfirmed, $label);
            } elseif (! $trusted && $differs) {
                $report(AiNameProblem::ColorFieldDiffers, $read->originalColor.' / '.$label);
            }
        }
        if (($facts->type['note'] ?? '') !== '') {
            $report(AiNameProblem::TypeDisputed, self::form($facts->type, NameSettings::languages()[0]), self::languagesOfNote($facts->type));
        }
        foreach ($unchosen as $code) {
            $report(AiNameProblem::FieldDiffers, $code);
        }
        foreach ($outside as $code) {
            $report(AiNameProblem::ChoiceOutsideRule, $code);
        }
        $dropped = self::droppedFromType($facts->type);
        if ($dropped !== '') {
            $report(AiNameProblem::TypeShortened, $dropped);
        }

        $names = [];
        $untranslated = ['type' => [], 'color' => []];
        $wordsUntranslated = $localesUntranslated = [];
        foreach ($orders as $locale => $order) {
            $texts = [
                'type' => $facts->type === null ? '' : self::form($facts->type, $locale),
                'brand' => (string) $brand,
                'model' => (string) $model,
                'color' => $color === null ? (string) $ownColor : self::form($color, $locale, $facts->type),
                'sku' => (string) $product->sku,
            ];
            $complete = true;
            foreach (['type' => $facts->type, 'color' => $color] as $block => $row) {
                if ($row !== null && $texts[$block] === '' && in_array($block, $order, true)) {
                    $untranslated[$block][] = $locale;
                    $complete = false;
                }
            }
            $words = ['extra' => $extra];
            foreach ($fields as $code => $values) {
                $words[AiNameBlock::FIELD.$code] = $values;
            }
            foreach (array_intersect_key($words, array_flip($order)) as $block => $values) {
                $translated = array_map(fn (NameField $value): ?string => $this->translated($value, $locale), $values);
                foreach (array_keys($translated, null, true) as $index) {
                    $wordsUntranslated[$values[$index]->text] = true;
                    $localesUntranslated[$locale] = $locale;
                    $complete = false;
                }
                $texts[$block] = implode($block === 'extra' ? ' ' : ', ', $translated);
            }
            $written = [];
            foreach ($order as $block) {
                if (AiNameBlock::fieldCode($block) !== null && ($texts[$block] ?? '') !== '') {
                    $written[] = $this->withAffixes($block, $texts[$block], $locale);
                }
            }
            foreach ([...$product->axes, ...$product->differing] as $code => $values) {
                foreach ($values as $value) {
                    $written[] = $this->withAffixes(AiNameBlock::FIELD.$code, $value, $locale);
                }
            }
            $tail = array_map(static fn (array $part): string => $part[$locale] ?? $part['en'], $facts->tail);
            // The same measure in a field is not written twice.
            $written = array_map(self::compact(...), $written);
            $texts['tail'] = implode(', ', array_filter($tail, static fn (string $part): bool => ! in_array(self::compact($part), $written, true)));
            $names[$locale] = $blocked || ! $complete ? null : $this->join($order, $texts, $locale);
        }

        foreach ($untranslated as $block => $locales) {
            if ($locales !== []) {
                $report(
                    $block === 'type' ? AiNameProblem::TypeUntranslated : AiNameProblem::ColorUntranslated,
                    implode(', ', array_map(static fn (string $locale): string => __('ai.language.'.$locale), $locales)),
                    $locales,
                );
            }
        }
        if ($wordsUntranslated !== [] && ! $blocked) {
            $report(AiNameProblem::WordsUntranslated, implode(', ', array_keys($wordsUntranslated)), array_values($localesUntranslated));
        }
        $long = array_filter(array_map(static fn (?string $name): int => mb_strlen((string) $name), $names), fn (int $length): bool => $length > $this->settings['max_length']);
        if ($long !== []) {
            $report(AiNameProblem::TooLong, (string) max($long), array_keys($long));
        }
        if (($facts->type['found'] ?? null) === '') {
            $report(AiNameProblem::TypeFromCard, self::form($facts->type, NameSettings::languages()[0]));
        }
        if ($facts->brand !== null) {
            $report(AiNameProblem::BrandFromName, $facts->brand);
        }
        if (blank($product->model) && $facts->model !== null) {
            $report(AiNameProblem::ModelFromName, $facts->model);
        }
        // A name in quotes is written as it stands: nobody has to say what it means.
        $outside = array_values(array_filter($facts->extra, static fn (string $word): bool => ! NameParser::isQuoted($word)));
        if (filled($product->model) && $facts->model !== null && ! self::isPartOf($facts->model, $product->model)) {
            array_unshift($outside, $facts->model);
        }
        if ($severalColors && $facts->originalColor !== null) {
            $outside[] = $facts->originalColor;
        }
        if ($outside !== []) {
            $report(AiNameProblem::ExtraWords, implode(' ', $outside));
        }

        return new NameResult($product, $facts, $names, $problems, array_map($this->compose(...), $product->variants));
    }

    /** «Petrol Blue» and «Elvie» are written as the supplier does, «BL» is a code nobody can read. */
    private static function isNameOfColor(string $color): bool
    {
        return preg_match('/\p{L}{4}/u', $color) === 1;
    }

    /** All its words stand in the model of the card: «AX-04/L (SG)» of «AX-04/L GREEN (SG)». */
    private static function isPartOf(string $words, string $model): bool
    {
        $split = static fn (string $text): array => preg_split('/[^\p{L}\p{N}\/.-]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_diff($split($words), $split($model)) === [];
    }

    /**
     * A note that quotes the word of some languages, «Footmuff», doubts that translation only. Any other is about the type itself.
     *
     * @param  array<string, mixed>  $type
     * @return list<string> empty for every language
     */
    private static function languagesOfNote(array $type): array
    {
        preg_match_all('/«([^»]+)»|"([^"]+)"|“([^”]+)”/u', $type['note'], $matches);
        $quoted = array_map(mb_strtolower(...), array_filter(array_merge($matches[1], $matches[2], $matches[3]), static fn (string $word): bool => mb_strlen($word) > 3));
        $about = static fn (string $words): bool => array_any($quoted, static fn (string $word): bool => str_contains(mb_strtolower($words), $word));

        return array_values(array_filter(NameSettings::languages(), static fn (string $locale): bool => $about($type['words'][$locale])));
    }

    /** @param array<string, mixed>|null $row colour of the dictionary */
    public static function filterColor(?array $row): ?string
    {
        return $row === null ? null : ($row['base'] ?: $row['id']);
    }

    /** @return list<string> values of fields the rules use: the same word in the supplier name says nothing new */
    private function knownValues(NameProduct $product): array
    {
        $used = array_filter(array_map(AiNameBlock::fieldCode(...), NameSettings::usedBlocks($this->settings)));
        $known = array_map(static fn (NameField $field): string => $field->text, array_values(array_intersect_key($product->fields, array_flip($used))));
        foreach (array_diff_key([...$product->axes, ...$product->differing], ['color' => true]) as $values) {
            array_push($known, ...$values);
        }

        // A bare number says too little to be recognised.
        return array_values(array_filter($known, static fn (string $value): bool => preg_match('/\p{L}/u', $value) === 1));
    }

    /**
     * Fields and free words of the name. A dictionary word goes to its field; without a place in the rule it stays among
     * the free words, so it is never lost.
     *
     * @param  list<string>  $used
     * @return array{0: array<string, list<NameField>>, 1: list<NameField>}
     */
    private function described(NameProduct $product, NameFacts $facts, array $used): array
    {
        $fields = array_map(static fn (NameField $field): array => [$field], $product->fields);
        $extra = array_map(static fn (string $word): NameField => self::freeWord($word), $facts->extra);
        foreach ($facts->values as $row) {
            // The supplier name speaks of one variant: it says nothing about a value that differs between them.
            if (isset($product->axes[$row['field']]) || isset($product->differing[$row['field']])) {
                continue;
            }
            $field = new NameField($row['found'], self::rowTexts($row, $row['found']));
            if ($row['field'] !== '' && in_array(AiNameBlock::FIELD.$row['field'], $used, true)) {
                // A field filled in the product is more exact than a word of the name.
                if (! isset($product->fields[$row['field']])) {
                    $fields[$row['field']][] = $field;
                }
            } else {
                $extra[] = $row['quoted'] ? new NameField($field->text, self::quoted($field->texts)) : $field;
            }
        }

        return [$fields, $extra];
    }

    private static function freeWord(string $word): NameField
    {
        if (NameParser::isQuoted($word)) {
            $text = NameParser::unquoted($word);

            return new NameField($text, self::quoted(self::ownTexts($text)));
        }
        $text = trim($word, " \t().,;:!");

        return new NameField($text, self::ownTexts($text));
    }

    /** @return array<string, string> the text itself in the languages that can read it */
    private static function ownTexts(string $text): array
    {
        return array_fill_keys(self::isCyrillic($text) ? [NameSettings::languages()[0]] : NameSettings::languages(), $text);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    private static function rowTexts(array $row, string $found): array
    {
        return $row['kind'] === AiNameWordKind::Keep->value
            ? array_fill_keys(NameSettings::languages(), $row['words'][NameSettings::languages()[0]] ?: $found)
            : array_filter($row['words'], filled(...));
    }

    /**
     * @param  array<string, string>  $texts
     * @return array<string, string>
     */
    private static function quoted(array $texts): array
    {
        foreach ($texts as $locale => $text) {
            [$open, $close] = self::QUOTES[$locale] ?? ['“', '”'];
            $texts[$locale] = $open.$text.$close;
        }

        return $texts;
    }

    /** Null when the shop has not said how the word is written in this language. */
    private function translated(NameField $value, string $locale): ?string
    {
        if (isset($value->texts[$locale])) {
            return $value->texts[$locale];
        }
        $row = $this->values->row($value->text);
        // A word of the dictionary waits for its translation, whatever letters it is written in.
        $texts = $row === null ? self::ownTexts($value->text) : self::rowTexts($row, $value->text);

        return $texts[$locale] ?? null;
    }

    private static function isCyrillic(string $text): bool
    {
        return preg_match('/\p{Cyrillic}/u', $text) === 1;
    }

    /**
     * The shown type may be shorter than the words it was recognised by; a synonym of the same length is not a loss.
     *
     * @param  array<string, mixed>|null  $type
     */
    private static function droppedFromType(?array $type): string
    {
        if ($type === null) {
            return '';
        }
        $words = static fn (string $text): array => preg_split('/[\s-]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $found = $words($type['found']);
        $shown = $words($type['words'][NameSettings::languages()[0]]);

        return $shown === [] || count($found) <= count($shown) ? '' : implode(' ', array_diff($found, $shown));
    }

    private static function compact(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $text));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $agreesWith  type of the product
     */
    private static function form(array $row, string $locale, ?array $agreesWith = null): string
    {
        $forms = array_map(trim(...), explode('/', $row['words'][$locale]));

        return $forms[(int) array_search($agreesWith['gender'][$locale] ?? 'm', NameSettings::FORMS, true)] ?? $forms[0];
    }

    private function withAffixes(string $block, string $text, string $locale): string
    {
        $options = NameSettings::optionsFor($this->settings, $block);

        return implode(' ', array_filter([$options['prefix'][$locale], $text, $options['suffix'][$locale]], filled(...)));
    }

    /**
     * @param  list<string>  $order
     * @param  array<string, string>  $texts
     */
    private function join(array $order, array $texts, string $locale): ?string
    {
        $name = '';
        foreach ($order as $block) {
            if (($texts[$block] ?? '') === '') {
                continue;
            }
            $text = $this->withAffixes($block, $texts[$block], $locale);
            // A brand or a model keeps its own spelling even at the start.
            $name = $name === ''
                ? (in_array($block, ['brand', 'model', 'sku'], true) ? $text : Str::ucfirst($text))
                : $name.AiNameSeparator::from(NameSettings::optionsFor($this->settings, $block)['separator'])->text().$text;
        }

        return $name === '' ? null : $name;
    }
}
