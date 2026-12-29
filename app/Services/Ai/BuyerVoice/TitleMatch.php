<?php

namespace App\Services\Ai\BuyerVoice;

use App\Services\Ai\Names\NameParser;

/**
 * Whether a title of a shop is about our model or about its neighbour: «Air-Z» is not «Air-Z Plus», in any trade.
 *
 * It looks at what stands right after the model. A colour, a quantity, a type of goods or a word that other models of the same
 * answer carry too says nothing about the model. A word of versions names another one. Everything else is not certain, and what
 * is not certain is never paid for.
 */
final class TitleMatch
{
    /** Words that makers of any goods put after a model to name another one. They win over every other explanation. */
    private const VERSIONS = [
        'plus', 'pro', 'max', 'mini', 'lite', 'light', 'ultra', 'air', 'neo', 'evo', 'sport', 'slim', 'compact', 'prime', 'premium', 'deluxe', 'lux', 'luxe',
        'classic', 'comfort', 'elite', 'advance', 'advanced', 'basic', 'essential', 'duo', 'trio', 'twin', 'gt', 'rs', 'se', 'fe', 'xl', 'xxl', 'xs',
        'ii', 'iii', 'iv', 'vi', 'vii', 'viii', '+', 'плюс', 'про', 'макс', 'міні', 'мини', 'лайт', 'ультра', 'спорт', 'люкс', 'преміум', 'премиум', 'класік', 'классик',
    ];

    /** After a number: «1 кс», «3 in 1», «2 pack». Units of measure come from the dictionary of the shop. */
    private const COUNTED = 'шт|штук|штуки|кс|pcs|pc|pieces|pack|szt|stk|stück|ks|db|x|х|in|w|в|en';

    /** @var array<string, true> */
    private readonly array $plain;

    private readonly string $units;

    /** @param array<string, mixed> $settings settings of names: their colours, types and units */
    public function __construct(array $settings)
    {
        $plain = [];
        foreach ([...$settings['colors'], ...$settings['types']] as $row) {
            foreach (preg_split('~[\s/,-]+~u', mb_strtolower(implode(' ', [...array_values($row['words']), ...(array) $row['also']])), flags: PREG_SPLIT_NO_EMPTY) as $word) {
                $plain[$word] = true;
            }
        }
        $this->plain = $plain;
        $this->units = implode('|', [self::COUNTED, ...array_keys(NameParser::units($settings['units']))]);
    }

    /**
     * @param  list<string>  $others  titles of the same answer
     * @return bool|null true: this very model; false: another one; null: not certain
     */
    public function of(VoiceModel $model, string $title, array $others = []): ?bool
    {
        if (! $model->isOfBrand($title)) {
            return false;
        }
        $after = $model->after($title);
        if ($after === null) {
            // A barcode has led here, but the shop does not name the model, or names a shorter one.
            return null;
        }
        $own = $model->after((string) $model->name) ?? [];
        $ownVersion = $this->version($own);
        if (VoiceModel::namesAnotherVersion($title, $model->model.' '.$model->name) || $this->stands($model, $title)) {
            return false;
        }
        $version = $this->version($after);
        if ($version !== $ownVersion) {
            // Our own name may say more than its model: then the title has to say it too.
            return $version === null ? null : false;
        }

        return $version !== null || $this->isPlain($after, self::words($own), $model, $others) ? true : null;
    }

    /** @param list<array{word: string, is_apart: bool}> $after the version named right after the model, behind colours and quantities */
    private function version(array $after): ?string
    {
        foreach ($this->withoutQuantities($after) as $place => $token) {
            $word = mb_strtolower($token['word']);
            if (in_array($word, self::VERSIONS, true) && ! ($word === '+' && $token['is_apart'])) {
                return $word === '+' || $word === 'плюс' ? 'plus' : $word;
            }
            // «Air-Z коляска Plus»: one plain word may stand between them.
            if ($place > 0 && ! isset($this->plain[$word])) {
                break;
            }
        }

        return null;
    }

    /** «Pro Air-Z»: the version may stand before the model as well. */
    private function stands(VoiceModel $model, string $title): bool
    {
        $before = $model->before($title);

        return $before !== null && in_array($before, self::VERSIONS, true)
            && ! in_array($before, self::words(VoiceModel::tokens($model->brand.' '.$model->name)), true);
    }

    /**
     * @param  list<array{word: string, is_apart: bool}>  $after
     * @param  list<string>  $own  words of our own name after the model
     * @param  list<string>  $others
     */
    private function isPlain(array $after, array $own, VoiceModel $model, array $others): bool
    {
        foreach ($this->withoutQuantities($after) as $token) {
            $word = mb_strtolower($token['word']);
            if (isset($this->plain[$word]) || in_array($word, $own, true)) {
                continue;
            }

            return $token['is_apart']
                // «Overmax X-Shard дрон»: a word in other letters than the model is a word of the shop.
                || (preg_match('/^\p{L}+$/u', $word) === 1 && self::isCyrillic($word) !== self::isCyrillic($model->model))
                || array_any($others, static fn (string $other): bool => $model->after($other) === null && in_array($word, self::words(VoiceModel::tokens($other)), true) && preg_match('/\d/', $word) !== 1);
        }

        return true;
    }

    /**
     * «1 кс», «12 kg», «3in1» and long article numbers.
     *
     * @param  list<array{word: string, is_apart: bool}>  $tokens
     * @return list<array{word: string, is_apart: bool}>
     */
    private function withoutQuantities(array $tokens): array
    {
        $kept = [];
        for ($place = 0; $place < count($tokens); $place++) {
            $word = $tokens[$place]['word'];
            if (preg_match('/^(?:\d+(?:'.$this->units.')\d*|\d{5,})$/iu', $word) === 1) {
                continue;
            }
            if (preg_match('/^\d+$/', $word) === 1 && preg_match('/^(?:'.$this->units.')$/iu', $tokens[$place + 1]['word'] ?? '') === 1) {
                // «3 in 1» has a number behind it as well.
                $place += preg_match('/^\d$/', $tokens[$place + 2]['word'] ?? '') === 1 ? 2 : 1;

                continue;
            }
            $kept[] = $tokens[$place];
        }

        return $kept;
    }

    /**
     * @param  list<array{word: string, is_apart: bool}>  $tokens
     * @return list<string>
     */
    private static function words(array $tokens): array
    {
        return array_map(static fn (array $token): string => mb_strtolower($token['word']), $tokens);
    }

    private static function isCyrillic(string $text): bool
    {
        return preg_match('/\p{Cyrillic}/u', $text) === 1;
    }
}
