<?php

namespace App\Services\Ai\BuyerVoice;

use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\Workspace;

/**
 * How shops call the types of goods of our dictionary, read from titles that are already paid for. Asks nobody and changes nothing:
 * a person confirms a word once for the whole type, and it works for every brand and model from then on.
 *
 * The proof is one product of the service under two titles that differ only in how they name the goods: «Проектор Overmax 3.6» and
 * «Overmax 3.6 Projektor». A word proven by two products is called sure. A word of a refused title is only a guess.
 */
final class TitleWords
{
    /** Newest searches looked through: their titles repeat the same words. */
    private const SEARCHES = 2000;

    private const SHOWN = 30;

    private const LONGEST = 4;

    /** «A cover for …» and «a stroller and a carrycot» are other goods and not another name of ours. */
    private const LINKS = ['для', 'до', 'на', 'к', 'for', 'für', 'do', 'dla', 'na', 'per', 'pour', 'para', 'voor', 'with', 'mit', 'z', 'з', 'с', 'con', 'avec', 'met', 'і', 'й', 'та', 'и', 'i', 'and', 'und', 'e', 'et', 'y', 'en'];

    /**
     * @param  array<string, mixed>  $settings  settings of names, saved or not
     * @return list<array{kind: 'word'|'same', type: string, text: string, products: int, is_sure: bool, titles: list<string>}> what to add to a type: a word, or the id of a type called the same; the best proven first
     */
    public function proposals(Workspace $workspace, array $settings): array
    {
        $phrases = $this->phrases($settings['types']);
        if ($phrases === []) {
            return [];
        }
        $products = $asked = [];
        BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNotNull('offers')->latest()->limit(self::SEARCHES)
            ->get(['id', 'model_key', 'offers'])
            ->each(static function (BuyerVoiceLookup $lookup) use (&$products, &$asked): void {
                foreach ($lookup->offers as $offer) {
                    $asked[$lookup->model_key][] = $offer['title'];
                    if ($offer['id'] !== null) {
                        $products[$offer['id']][$offer['title']] = true;
                    }
                }
            });

        $found = [];
        foreach ($products as $titles) {
            $this->compare(array_keys($titles), $phrases, $settings['types'], $found);
        }
        $this->guess($workspace, $asked, $settings['types'], $phrases, $found);

        // A word already proven for one type is no guess for another.
        $sure = array_column(array_filter($found, static fn (array $row): bool => $row['kind'] === 'word' && count($row['proofs']) > 1), 'text');
        $found = array_filter($found, static fn (array $row): bool => count($row['proofs']) > 1 || $row['kind'] === 'same' || ! in_array($row['text'], $sure, true));
        $proposals = array_map(static fn (array $row): array => [
            'kind' => $row['kind'], 'type' => $row['type'], 'text' => $row['text'], 'products' => count($row['proofs']), 'is_sure' => count($row['proofs']) > 1, 'titles' => $row['titles'],
        ], array_values($found));
        usort($proposals, static fn (array $a, array $b): int => [$b['products'], $a['type'], $a['text']] <=> [$a['products'], $b['type'], $b['text']]);

        return array_slice($proposals, 0, self::SHOWN);
    }

    /**
     * @param  list<string>  $titles  of one product
     * @param  array<string, list<string>>  $phrases
     * @param  list<array<string, mixed>>  $types
     * @param  array<string, array<string, mixed>>  $found
     */
    private function compare(array $titles, array $phrases, array $types, array &$found): void
    {
        $read = array_map(fn (string $title): array => [$title, $words = self::words($title), $this->phraseIn($words, $phrases)], $titles);
        foreach ($read as [$named, $words, $phrase]) {
            if ($phrase === null || count($phrases[$phrase]) !== 1) {
                continue;
            }
            [$type] = $phrases[$phrase];
            $rest = self::without($words, $phrase);
            foreach ($read as [$title, $others, $other]) {
                if ($title === $named || $rest === []) {
                    continue;
                }
                if ($other !== null) {
                    [$second] = $phrases[$other];
                    if (count($phrases[$other]) === 1 && $second !== $type && self::isSame(self::without($others, $other), $rest) && ! self::areSame($types, $type, $second)) {
                        self::add($found, 'same', min($type, $second), max($type, $second), implode(' ', $rest), [$named, $title]);
                    }
                } elseif (($word = self::difference($others, $rest)) !== null) {
                    self::add($found, 'word', $type, $word, implode(' ', $rest), [$named, $title]);
                }
            }
        }
    }

    /**
     * Refused titles of our own models: one unknown phrase stands where the type should be. The narrower of two types of one category
     * is a guess too: «прогулянкова коляска» is a «коляска».
     *
     * @param  array<string, list<string>>  $asked  titles by model
     * @param  list<array<string, mixed>>  $rows  types of the dictionary
     * @param  array<string, list<string>>  $phrases
     * @param  array<string, array<string, mixed>>  $found
     */
    private function guess(Workspace $workspace, array $asked, array $rows, array $phrases, array &$found): void
    {
        $types = array_column($rows, null, 'id');
        // A card says its type in its key, also when its reviews are set aside.
        $keys = array_unique([...array_map(strval(...), array_keys($asked)), ...BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNotNull('model_key')->distinct()->pluck('model_key')->all()]);
        // «Plus» belongs to models and never names goods.
        $taken = array_flip(array_merge([], ...array_map(static fn (string $key): array => VoiceModel::wordsOf(explode('#', $key, 2)[0]), array_values($keys))));
        foreach ($keys as $key) {
            [$base, $type] = [...explode('#', $key), ''];
            if (! isset($types[$type])) {
                continue;
            }
            $rest = VoiceModel::wordsOf($base);
            $name = implode(' ', $rest);
            foreach (array_unique([...$asked[$key] ?? [], ...$asked[SavedReviews::ASIDE.$base] ?? []]) as $title) {
                $words = self::words($title);
                $phrase = $this->phraseIn($words, $phrases);
                if ($phrase === null) {
                    $word = self::difference($words, $rest);
                    if ($word !== null && array_intersect_key(array_flip(explode(' ', $word)), $taken) === []) {
                        self::add($found, 'word', $type, $word, $name, [$title]);
                    }

                    continue;
                }
                [$second] = $phrases[$phrase];
                $word = in_array($type, $phrases[$phrase], true) ? self::difference($words, $rest) : null;
                if ($word !== null && $word !== $phrase && array_intersect_key(array_flip(explode(' ', $word)), $taken) === []) {
                    // «Проектор мультимедійний» where the dictionary has «проектор».
                    self::add($found, 'word', $type, $word, $name, [$title]);
                }
                if (count($phrases[$phrase]) === 1 && $second !== $type && self::isSame(self::without($words, $phrase), $rest)
                    && $types[$second]['category'] !== null && $types[$second]['category'] === $types[$type]['category']
                    && ! self::areSame($rows, $type, $second) && self::isNarrower($types[$second], $types[$type])) {
                    self::add($found, 'same', min($type, $second), max($type, $second), $name, [$title]);
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @return array<string, list<string>> words of the dictionary in small letters => ids of types that have them, the longest first
     */
    private function phrases(array $types): array
    {
        $phrases = [];
        foreach ($types as $type) {
            foreach (self::wordings($type) as $phrase) {
                $phrases[$phrase][] = $type['id'];
            }
        }
        uksort($phrases, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $phrases;
    }

    /** @return list<string> every way the dictionary writes the type */
    private static function wordings(array $type): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (string $text): string => implode(' ', VoiceModel::wordsOf($text)),
            preg_split('/[,\/]/u', implode(',', [...array_values($type['words']), $type['also']])) ?: [],
        ), filled(...))));
    }

    /** One of the two has a word of the other with something added to it, and it is not «for» the other. */
    private static function isNarrower(array $one, array $two): bool
    {
        foreach (self::wordings($one) as $a) {
            foreach (self::wordings($two) as $b) {
                [$longer, $shorter] = mb_strlen($a) > mb_strlen($b) ? [explode(' ', $a), explode(' ', $b)] : [explode(' ', $b), explode(' ', $a)];
                if ($longer !== $shorter && array_diff($shorter, $longer) === [] && array_intersect($longer, self::LINKS) === []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $types */
    private static function areSame(array $types, string $one, string $two): bool
    {
        $same = array_column($types, 'same', 'id');

        return in_array($two, $same[$one] ?? [], true) || in_array($one, $same[$two] ?? [], true);
    }

    /** @return list<string> words of a title without «1 шт», with «4.2» in two words as keys of models have it */
    private static function words(string $title): array
    {
        $words = VoiceModel::wordsOf((string) preg_replace('/(?<![\p{L}\p{N}.,])1\s*(?:'.TitleMatch::PIECE.')(?![\p{L}\p{N}])\.?/iu', ' ', $title));

        return $words === [] ? [] : explode(' ', str_replace('.', ' ', implode(' ', $words)));
    }

    /**
     * @param  list<string>  $words
     * @param  array<string, list<string>>  $phrases
     */
    private function phraseIn(array $words, array $phrases): ?string
    {
        $text = ' '.implode(' ', $words).' ';

        return array_find_key($phrases, static fn (array $ids, string $phrase): bool => str_contains($text, ' '.$phrase.' '));
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function without(array $words, string $phrase): array
    {
        $text = ' '.implode(' ', $words).' ';
        $at = strpos($text, ' '.$phrase.' ');

        return VoiceModel::wordsOf($at === false ? $text : substr($text, 0, $at).' '.substr($text, $at + strlen($phrase) + 2));
    }

    /**
     * The one run of words that is in a title and not in the rest of it. Null when anything else differs, or when it cannot name goods.
     *
     * @param  list<string>  $words
     * @param  list<string>  $rest
     */
    private static function difference(array $words, array $rest): ?string
    {
        $length = count($words) - count($rest);
        if ($rest === [] || $length < 1 || $length > self::LONGEST) {
            return null;
        }
        for ($start = 0; $start + $length <= count($words); $start++) {
            $run = array_slice($words, $start, $length);
            if (self::isSame([...array_slice($words, 0, $start), ...array_slice($words, $start + $length)], $rest)) {
                return preg_match('/^[\p{L} ]{3,}$/u', implode(' ', $run)) === 1 && array_intersect($run, self::LINKS) === [] ? implode(' ', $run) : null;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $one
     * @param  list<string>  $two
     */
    private static function isSame(array $one, array $two): bool
    {
        sort($one);
        sort($two);

        return $one === $two;
    }

    /**
     * @param  array<string, array<string, mixed>>  $found
     * @param  list<string>  $titles
     */
    private static function add(array &$found, string $kind, string $type, string $text, string $proof, array $titles): void
    {
        $key = $kind.'|'.$type.'|'.$text;
        $found[$key] ??= ['kind' => $kind, 'type' => $type, 'text' => $text, 'proofs' => [], 'titles' => $titles];
        // «Sony WH-1000XM4» and «WH-1000XM4 Sony» are one product and prove a word once.
        $words = explode(' ', $proof);
        sort($words);
        $found[$key]['proofs'][implode(' ', $words)] = true;
    }
}
