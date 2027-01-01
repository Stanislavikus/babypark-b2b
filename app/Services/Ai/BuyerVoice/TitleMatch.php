<?php

namespace App\Services\Ai\BuyerVoice;

use App\Services\Ai\Names\NameParser;
use App\Services\Ai\Names\NameProduct;

/**
 * Whether a title of a shop is about our model, in any trade. There is no list of versions and none of accessories: «Plus»,
 * «Adventure» and «Rain Cover» are the same thing here, a word nobody has explained.
 *
 * A title and our own name are taken apart by the one parser of names. Only a brand, a model, a type of goods, a colour of the
 * dictionaries of the shop, our own article numbers and «one piece» are explained. All other words have to be the same on both
 * sides, wherever they stand. When our card says what the goods are, a title has to say it too: a bare «Anex Air-Z» is the stroller
 * and not the rain cover of our card, and nothing in it tells us so. What is not proven is never paid for.
 */
final class TitleMatch
{
    /** Units of a single piece: «1 шт», «1 ks». They say how much is sold and not what. */
    public const PIECE = 'шт|штука|кс|pcs|pc|piece|szt|stk|stück|ks|db';

    /** A shorter number of ours may as well be a word or a number of another model. */
    private const CODE_LETTERS = 5;

    /** A shorter word may begin the name of a colour by chance. */
    private const NOUN_LETTERS = 6;

    private readonly NameParser $parser;

    /** @var array<string, string> id of the colour by its form in small letters */
    private readonly array $colorWords;

    /** @var array<string, array<string, mixed>> rows of the dictionary by id */
    private readonly array $types;

    /** @param array<string, mixed> $settings settings of names: their colours, types and units */
    public function __construct(array $settings)
    {
        $this->parser = new NameParser($settings);
        $this->types = array_column($settings['types'], null, 'id');
        $words = [];
        foreach ($settings['colors'] as $color) {
            foreach (preg_split('/[\/,]/u', mb_strtolower(implode('/', [...array_values($color['words']), $color['also']]))) ?: [] as $form) {
                $words[trim($form)] = (string) $color['id'];
            }
        }
        $this->colorWords = $words;
    }

    /**
     * Our product as a model. Words of its names that nothing explains belong to the model: a short field does not make «Plus» plain.
     *
     * The name of the supplier and our own are both read, for each may leave out what the other says: «Anex Air-Z» of the supplier is
     * «Коляска Anex Air-Z Plus» here.
     *
     * @return VoiceModel|null null also when the two names speak of different goods: nobody knows whose reviews to look for
     */
    public function model(NameProduct $product, ?string $brand, ?string $model, ?string $barcode): ?VoiceModel
    {
        $name = $product->original() ?? $product->name;
        $prepared = $product->name === $name ? null : $product->name;
        // An unknown word is a colour when the card says so: «колір Elvie».
        $short = VoiceModel::of($brand, $model, $barcode, $name, $product->codes, [...$product->colors, ...self::namedColors($product->name)], $prepared);
        if ($short === null) {
            return null;
        }
        if ($prepared !== null) {
            [$theirs, $ours] = [$this->read($short, $name)['types'], $this->read($short, $prepared)['types']];
            if ($theirs !== [] && $ours !== [] && array_intersect([...$theirs, ...$this->sameTypes($theirs)], $ours) === []) {
                return null;
            }
        }
        $own = $this->own($short);

        return $short->with($own['words'], $own['types'][0] ?? null, $own['kind']);
    }

    /**
     * @param  bool  $needsType  other goods of the shop have the same model, so a title has to name exactly our type
     * @return bool|null true: this very model; false: surely another one; null: not proven
     */
    public function of(VoiceModel $model, string $title, bool $needsType = false): ?bool
    {
        return match ($this->verdict($model, $title, $needsType)) {
            TitleVerdict::Ours => true,
            TitleVerdict::Other => false,
            default => null,
        };
    }

    /**
     * One product of the service has a title in every country. One of them has to prove it, and none may say more than we know: other
     * goods, another version, or a word that nothing explains. The same laptop is a plain «T14» in one country and a «T14 G2» in another.
     *
     * One more title can therefore only prove or refuse, and never takes a refusal back: «Plus» and «Pro» are not two translations.
     *
     * @param  list<string>  $titles
     */
    public function owns(VoiceModel $model, array $titles, bool $needsType = false): bool
    {
        $isProven = false;
        foreach (array_unique($titles) as $title) {
            // The product is of our brand by its other titles: «Air-Z Plus» without the brand is no less a doubt.
            $verdict = $this->verdict($model, $model->mentionsBrand($title) ? $title : $model->brand.' '.$title, $needsType);
            if (! in_array($verdict, [TitleVerdict::Ours, TitleVerdict::Less], true)) {
                return false;
            }
            $isProven = $isProven || ($verdict === TitleVerdict::Ours && $model->mentionsBrand($title));
        }

        return $isProven;
    }

    public function verdict(VoiceModel $model, string $title, bool $needsType = false): TitleVerdict
    {
        return $this->compare($model, $title, $needsType)['verdict'];
    }

    /** @return array{verdict: TitleVerdict, foreign: list<string>} words of the title that nothing explains */
    private function compare(VoiceModel $model, string $title, bool $needsType): array
    {
        $is = static fn (TitleVerdict $verdict, array $foreign = []): array => ['verdict' => $verdict, 'foreign' => array_values($foreign)];
        if (! $model->isOfBrand($title) || VoiceModel::namesAnotherVersion($title, $model->model.' '.$model->name)) {
            return $is(TitleVerdict::Other);
        }
        $own = $this->own($model);
        $found = $this->read($model, $title);
        // Any type the dictionary gives to our word is ours, except when the shop itself sells the model as goods of two types.
        $accepted = $needsType ? (count($own['types']) === 1 ? $own['types'] : []) : [...$own['types'], ...$this->sameTypes($own['types'])];
        if ($own['types'] !== [] && array_diff($this->meant($found['types'], $own['types']), $accepted) !== []) {
            return $is(TitleVerdict::Goods);
        }
        $said = [...$found['kind'], ...$found['words']];
        $isNamed = $model->isNamedIn($title);
        // Our card does not say what it is and the title does: that is more than we know.
        $foreign = array_diff([...($own['types'] === [] ? $found['type'] : []), ...$said], $own['words'], $own['kind'], $isNamed ? [] : VoiceModel::wordsOf($model->model));
        if ($foreign !== []) {
            return $is(TitleVerdict::Words, $foreign);
        }
        $saysGoods = match (true) {
            $own['types'] !== [] => $found['types'] !== [],
            $own['kind'] !== [] => array_diff($own['kind'], $said) === [],
            // Our own card does not say what it is either.
            default => ! $needsType && ! $model->isAccessory,
        };

        // A barcode may lead to a title that names a shorter model or none.
        return $is($isNamed && $saysGoods && array_diff($own['words'], $said) === [] ? TitleVerdict::Ours : TitleVerdict::Less);
    }

    /**
     * These titles use our model for goods of another type, «Дощовик Anex Air-Z» when ours is the stroller, or for goods of several
     * types when our card does not say what it is.
     *
     * @param  list<string>  $titles
     */
    public function isShared(VoiceModel $model, array $titles): bool
    {
        $own = $this->own($model)['types'];
        $types = array_filter(array_map(fn (string $title): array => $model->isNamedIn($title) ? $this->read($model, $title)['types'] : [], $titles));

        return $own === []
            ? $types !== [] && array_intersect(...array_values($types), ...[reset($types)]) === []
            : array_any($types, fn (array $of): bool => array_intersect($of, [...$own, ...$this->sameTypes($own)]) === []);
    }

    /**
     * A word may name goods of several types: «wózek» is a stroller and a trolley. When ours is among them, those of other categories are not meant.
     *
     * @param  list<string>  $types
     * @param  list<string>  $own
     * @return list<string>
     */
    private function meant(array $types, array $own): array
    {
        $categories = array_filter(array_map(fn (string $id): ?int => $this->types[$id]['category'] ?? null, $own));

        return array_intersect($types, $own) === [] || $categories === [] ? $types : array_values(array_filter(
            $types,
            fn (string $id): bool => in_array($id, $own, true) || in_array($this->types[$id]['category'] ?? null, [null, ...$categories], true),
        ));
    }

    /**
     * Types a person has called the same in titles of shops, whichever of the two says so.
     *
     * @param  list<string>  $types
     * @return list<string>
     */
    private function sameTypes(array $types): array
    {
        $same = array_merge(...array_map(fn (string $id): array => $this->types[$id]['same'] ?? [], $types));
        foreach ($this->types as $id => $row) {
            if (array_intersect($row['same'] ?? [], $types) !== []) {
                $same[] = $id;
            }
        }

        return $same;
    }

    /**
     * Everything our card says, in the name of the supplier and in our own.
     *
     * @return array{types: list<string>, type: list<string>, kind: list<string>, words: list<string>}
     */
    private function own(VoiceModel $model): array
    {
        $own = $this->read($model, (string) $model->name);
        if ($model->prepared === null) {
            return $own;
        }
        $prepared = $this->read($model, $model->prepared);
        $types = array_values(array_intersect($own['types'], $prepared['types']));
        foreach (['type', 'kind', 'words'] as $part) {
            $own[$part] = array_values(array_unique([...$own[$part], ...$prepared[$part]]));
        }

        return [...$own, 'types' => $types !== [] ? $types : ($own['types'] !== [] ? $own['types'] : $prepared['types'])];
    }

    /**
     * @return array{types: list<string>, type: list<string>, kind: list<string>, words: list<string>} types of goods the type word may mean, that word itself, words of the kind of
     *                                                                                                 goods in front of the brand, and every other word nothing explains, in their order
     */
    private function read(VoiceModel $model, string $text): array
    {
        $text = VoiceModel::readable($text);
        $colors = self::namedColors($text);
        // The parser keeps quoted text apart and drops a lone sign: here every word counts.
        $text = (string) preg_replace('/[«»"“”„*]/u', ' ', $text);
        $front = VoiceModel::wordsOf($model->before($text));
        $text = (string) preg_replace('/(?<![\p{L}\p{N}.,])1\s*(?:'.self::PIECE.')(?![\p{L}\p{N}])\.?/iu', ' ', $model->without($text));
        $text = str_replace('+', ' plus ', $text);
        $codes = array_values(array_filter($model->codes, static fn (string $code): bool => mb_strlen($code) >= self::CODE_LETTERS && preg_match('/\d/', $code) === 1));
        $facts = $this->parser->parse($text, new NameProduct('', $text, codes: $codes));

        $words = [
            $facts->type === null ? $facts->firstWord : '',
            ...array_column($facts->values, 'found'),
            (string) $facts->model,
            ...$facts->extra,
            $facts->color === null ? (string) $facts->originalColor : '',
            ...array_map(static fn (array $texts): string => (string) reset($texts), $facts->tail),
        ];
        $known = VoiceModel::wordsOf(implode(' ', [...$model->colors, ...$colors]));
        $words = array_values(array_filter(array_unique(VoiceModel::wordsOf(implode(' ', $words))), static fn (string $word): bool => ! in_array($word, $known, true)));
        $colors = array_filter(array_map(fn (string $word): ?string => $this->colorOf($word), array_combine($words, $words)), filled(...));
        $words = array_values(array_diff($words, array_map(strval(...), array_keys($colors))));
        if ($facts->color !== null) {
            $colors[mb_strtolower((string) $facts->originalColor)] = $facts->color['id'];
        }
        // A word in the letters of the model may be a part of it even there: «Pro Anex Air-Z».
        $kind = array_values(array_filter($words, static fn (string $word): bool => in_array($word, $front, true)
            && preg_match('/^\p{L}+$/u', $word) === 1 && self::isCyrillic($word) !== self::isCyrillic($model->model)));

        $words = array_values(array_diff($words, $kind));
        // Goods that come in colours have one in their data. Without it «Red» may be what tells one whisky or perfume from another.
        $colors = $model->colors === [] ? array_values(array_unique($colors)) : [];

        return [
            'types' => $facts->type === null ? [] : array_map(strval(...), array_keys($this->parser->typesOf($facts->type['found']))),
            'type' => VoiceModel::wordsOf((string) ($facts->type['found'] ?? '')),
            'kind' => $kind,
            'words' => [...VoiceModel::counted($words, VoiceModel::wordsOf($text)), ...$colors],
        ];
    }

    /** A shade is also named by its noun: «антрацит» where the dictionary has «антрацитовий». */
    private function colorOf(string $word): ?string
    {
        $row = $this->parser->color($word);
        if ($row !== null || mb_strlen($word) < self::NOUN_LETTERS) {
            return $row['id'] ?? null;
        }

        return array_find($this->colorWords, static fn (string $id, string $form): bool => str_starts_with($form, $word) && mb_strlen($form) - mb_strlen($word) <= 4);
    }

    private static function isCyrillic(string $text): bool
    {
        return preg_match('/\p{Cyrillic}/u', $text) === 1;
    }

    /** @return list<string> */
    private static function namedColors(string $text): array
    {
        preg_match_all('/(?<!\p{L})(?:колір|цвет|colou?r|farbe)\s*:?\s+(\p{L}[\p{L}\'-]*)/iu', $text, $found);

        return $found[1];
    }
}
