<?php

namespace App\Services\Ai\BuyerVoice;

use App\Services\Ai\Names\NameParser;
use App\Services\Ai\Names\NameProduct;

/**
 * Whether a title of a shop is about our model, in any trade. There is no list of versions: «Plus», «Adventure» and «Rain Cover»
 * are the same thing here, a word nobody has explained.
 *
 * A title and our own name are taken apart by the one parser of names. Only a brand, a model, a type of goods, a colour of the
 * dictionaries of the shop, our own article numbers and «one piece» are explained. All other words have to be the same on both
 * sides, wherever they stand. Only the kind of goods in front of our own brand, «Дриль Makita …», may be left out by a title, as
 * long as nothing says that the model is used for other goods too. What is not proven is never paid for.
 */
final class TitleMatch
{
    /** Units of a single piece: «1 шт», «1 ks». They say how much is sold and not what. */
    private const PIECE = 'шт|штука|кс|pcs|pc|piece|szt|stk|stück|ks|db';

    /** A shorter number of ours may as well be a word or a number of another model. */
    private const CODE_LETTERS = 5;

    private readonly NameParser $parser;

    /** @param array<string, mixed> $settings settings of names: their colours, types and units */
    public function __construct(array $settings)
    {
        $this->parser = new NameParser($settings);
    }

    /** Our product as a model. Words of its name that nothing explains belong to the model: a short field does not make «Plus» plain. */
    public function model(NameProduct $product, ?string $brand, ?string $model, ?string $barcode): ?VoiceModel
    {
        $name = $product->original() ?? $product->name;
        // An unknown word is a colour when the card says so: «колір Elvie».
        $short = VoiceModel::of($brand, $model, $barcode, $name, $product->codes, [...$product->colors, ...self::namedColors($product->name)]);
        if ($short === null) {
            return null;
        }
        $own = $this->read($short, $name);

        return $short->with($own['words'], $own['type'], $own['kind']);
    }

    /**
     * @param  bool  $needsType  other goods of the shop have the same model, so a title without a type may be about them
     * @return bool|null true: this very model; false: surely another one; null: not proven
     */
    public function of(VoiceModel $model, string $title, bool $needsType = false): ?bool
    {
        if (! $model->isOfBrand($title) || VoiceModel::namesAnotherVersion($title, $model->model.' '.$model->name)) {
            return false;
        }
        if (! $model->isNamedIn($title)) {
            // A barcode has led here, but the shop does not name the model, or names a shorter one.
            return null;
        }
        $own = $this->read($model, (string) $model->name);
        $found = $this->read($model, $title);
        $said = [...$found['kind'], ...$found['words']];
        $isNamed = $own['type'] === null ? array_diff($own['kind'], $said) === [] : $found['type'] === $own['type'];
        $isSameKind = $isNamed || ($found['type'] === null && ! $needsType && ! $model->isAccessory);

        return $isSameKind && ($found['type'] === null || $found['type'] === $own['type'])
            && array_diff($said, $own['words'], $own['kind']) === [] && array_diff($own['words'], $said) === [] ? true : null;
    }

    /** The title uses our model for goods of another type: «Дощовик Anex Air-Z» when ours is the stroller. */
    public function isOfOtherGoods(VoiceModel $model, string $title): bool
    {
        if (! $model->isNamedIn($title)) {
            return false;
        }
        $type = $this->read($model, $title)['type'];

        return $type !== null && $type !== $this->read($model, (string) $model->name)['type'];
    }

    /**
     * @return array{type: ?string, kind: list<string>, words: list<string>} the type of goods from the dictionary, words of the kind
     *                                                                       of goods in front of the brand, and every other word nothing explains, in their order
     */
    private function read(VoiceModel $model, string $text): array
    {
        $colors = self::namedColors($text);
        // The parser keeps quoted text apart and drops a lone sign: here every word counts.
        $text = (string) preg_replace('/[«»"“”„*]/u', ' ', $text);
        $front = VoiceModel::wordsOf($model->before($text));
        $text = (string) preg_replace('/(?<![\p{L}\p{N}.,])1\s*(?:'.self::PIECE.')(?![\p{L}\p{N}])\.?/iu', ' ', $model->without($text));
        $text = str_replace('+', ' plus ', $text);
        $codes = array_values(array_filter($model->codes, static fn (string $code): bool => mb_strlen($code) >= self::CODE_LETTERS && preg_match('/\d/', $code) === 1));
        $facts = $this->parser->parse($text, new NameProduct('', $text, $model->brand, $model->model, codes: $codes));

        $words = [
            $facts->type === null ? $facts->firstWord : '',
            ...array_column($facts->values, 'found'),
            (string) $facts->model,
            ...$facts->extra,
            $facts->color === null ? (string) $facts->originalColor : '',
            ...array_map(static fn (array $texts): string => (string) reset($texts), $facts->tail),
        ];
        $known = VoiceModel::wordsOf(implode(' ', [...$model->colors, ...$colors]));
        $words = array_values(array_filter(
            array_unique(VoiceModel::wordsOf(implode(' ', $words))),
            fn (string $word): bool => ! in_array($word, $known, true) && $this->parser->color($word) === null,
        ));
        // A word in the letters of the model may be a part of it even there: «Pro Anex Air-Z».
        $kind = array_values(array_filter($words, static fn (string $word): bool => in_array($word, $front, true)
            && preg_match('/^\p{L}+$/u', $word) === 1 && self::isCyrillic($word) !== self::isCyrillic($model->model)));

        return ['type' => $facts->type['id'] ?? null, 'kind' => $kind, 'words' => array_values(array_diff($words, $kind))];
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
