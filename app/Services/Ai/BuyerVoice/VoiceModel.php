<?php

namespace App\Services\Ai\BuyerVoice;

use Normalizer;

/** A brand and a model as buyers search for them, and the check that a found title is about the same model. */
final readonly class VoiceModel
{
    /** «A cover for …»: what stands before the brand is an accessory of the model and not the model. */
    private const FOR = '(?:для|до|for|für|do|dla|pro|per|pour|para|voor|pentru|till|til)';

    private const GENERATION = '(?:gen|generation|mk|mark|ver|version|поколение|поколения|покоління|версия|версія)';

    /** So many digits are an article number and not two numbers: «85 020» is «85020», and «1-2» is not «12». */
    private const NUMBER_DIGITS = 5;

    /**
     * @param  string  $model  as the card has it, sometimes shorter than the name of the product
     * @param  string  $full  the model with every word of the name that nothing explains: «Air-Z Plus»
     * @param  string  $shortKey  brand and model of the card only: different goods may share it
     * @param  list<string>  $codes  our article numbers and barcodes
     * @param  list<string>  $colors  colours of our product
     * @param  string|null  $type  type of goods in the dictionary of the shop
     * @param  string  $goods  the type and words of the kind of goods in front of the brand
     * @param  string|null  $prepared  our own name of the product when it differs from the one of the supplier
     */
    private function __construct(
        public string $brand,
        public string $model,
        public string $full,
        public string $key,
        public string $shortKey,
        public ?string $barcode,
        public bool $isAccessory,
        public ?string $name,
        public array $codes,
        public array $colors,
        public ?string $type = null,
        public string $goods = '',
        public ?string $prepared = null,
    ) {}

    /**
     * @param  string|null  $name  name of the product: tells an accessory of a model from the model itself
     * @param  list<string>  $codes
     * @param  list<string>  $colors
     * @param  string|null  $prepared  our own name of the product when it differs from the one of the supplier
     */
    public static function of(?string $brand, ?string $model, ?string $barcode = null, ?string $name = null, array $codes = [], array $colors = [], ?string $prepared = null): ?self
    {
        $brand = trim((string) $brand);
        $model = trim((string) $model);
        [$brandKey, $modelKey] = [self::words($brand), self::words($model)];

        if ($brandKey === '' || $modelKey === '' || mb_strlen($brandKey.$modelKey) > 160) {
            return null;
        }
        $isAccessory = array_any(array_filter([$name, $prepared], filled(...)), static fn (string $name): bool => preg_match('/(?<!\p{L})(?:для|for|für|dla|pour|para|per|voor)(?!\p{L}).*'.preg_quote(self::normalize($brand), '/').'/u', self::normalize($name)) === 1);

        // Reviews of the model itself must not be shown at its bag or cover.
        $key = str_replace('.', ' ', $brandKey.'|'.$modelKey).($isAccessory ? '#'.$barcode : '');
        $model = mb_substr($model, 0, 160);

        return new self(mb_substr($brand, 0, 120), $model, $model, $key, $key, $barcode, $isAccessory, $name, $codes, $colors, prepared: $prepared);
    }

    /**
     * The same product told from others with the same short model.
     *
     * @param  list<string>  $words  words of its name that nothing explains
     * @param  list<string>  $kind  words of the kind of goods
     * @return self|null null when there are too many of them to be a model
     */
    public function with(array $words, ?string $type, array $kind): ?self
    {
        $words = array_map(self::plain(...), $words);
        $full = implode(' ', [$this->model, ...$words]);
        [$short, $accessory] = [...explode('#', $this->shortKey, 2), ''];
        $goods = implode(' ', array_filter([$type, ...$kind], filled(...)));
        $key = implode(' ', [$short, ...array_map(static fn (string $word): string => str_replace('.', ' ', $word), $words)]);
        $key .= rtrim('#'.implode('#', array_filter([$accessory, $goods], filled(...))), '#');

        return mb_strlen($full) > 160 || mb_strlen($key) > 191
            ? null
            : new self($this->brand, $this->model, $full, $key, $this->shortKey, $this->barcode, $this->isAccessory, $this->name, $this->codes, $this->colors, $type, $goods, $this->prepared);
    }

    /** Another card of the same model: its colours and numbers are ours as well, whichever card comes first. */
    public function and(self $other): self
    {
        return new self(
            $this->brand, $this->model, $this->full, $this->key, $this->shortKey, $this->barcode ?? $other->barcode, $this->isAccessory, $this->name,
            array_values(array_unique([...$this->codes, ...$other->codes])), array_values(array_unique([...$this->colors, ...$other->colors])), $this->type, $this->goods, $this->prepared,
        );
    }

    public function query(): string
    {
        // The model of some shops already begins with the brand.
        return self::holds($this->full, $this->brand) ? $this->full : $this->brand.' '.$this->full;
    }

    /** Both the brand and the whole model must stand in the title; «Air-X», «Air X» and «AirX» are the same. */
    public function isNamedIn(string $title): bool
    {
        return $this->isOfBrand($title) && self::holds($title, $this->model);
    }

    /** The brand stands in the title in any role. */
    public function mentionsBrand(string $title): bool
    {
        return self::holds($title, $this->brand);
    }

    /** The brand stands in the title, and not as the goods an accessory is for. */
    public function isOfBrand(string $title): bool
    {
        return self::holds($title, $this->brand)
            && ($this->isAccessory || preg_match('/(?<!\p{L})'.self::FOR.' '.preg_quote(self::normalize($this->brand), '/').'(?!\p{L})/u', self::normalize($title)) !== 1);
    }

    /** The text without our brand and model, wherever they stand. */
    public function without(string $text): string
    {
        foreach ([$this->model, $this->brand] as $words) {
            // «5» may stand in a title twice and say two things.
            $text = (string) preg_replace(self::pattern($words), ' ', $text, preg_match('/\p{L}/u', $words) === 1 ? -1 : 1);
        }

        return $text;
    }

    /** What stands in front of our brand and model. */
    public function before(string $text): string
    {
        $places = array_filter(array_map(static fn (string $words): int|false => preg_match(self::pattern($words), $text, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : false, [$this->model, $this->brand]), is_int(...));

        return $places === [] ? '' : substr($text, 0, min($places));
    }

    private static function pattern(string $words): string
    {
        return '/'.self::joined($words, '[^\p{L}\d+]').'/iu';
    }

    /**
     * Words of a model in a row. «P 85 020» may be written as «P85020», and «4.2» is neither «42» nor a part of «4.2.1».
     *
     * @param  string  $gap  what may stand between two words
     */
    private static function joined(string $words, string $gap): string
    {
        $parts = self::wordsOf($words);
        $pattern = '';
        foreach ($parts as $place => $part) {
            $previous = $parts[$place - 1] ?? '';
            $isNumber = ctype_digit(substr($previous, -1)) && ctype_digit($part[0]);
            $pattern .= $place === 0 ? '' : ($isNumber && strlen($previous.$part) < self::NUMBER_DIGITS ? '(?:(?![.,]\d)'.$gap.')+' : $gap.'*');
            $pattern .= str_replace('\.', '[.,]', preg_quote($part, '/'));
        }

        return '(?<![\p{L}\d]|\d[.,])'.$pattern.'(?![\p{L}\d]|[.,]\d)';
    }

    /**
     * Words with every number in them as often as it is there: «5 5» has the words «5» and «5×2».
     *
     * @param  list<string>  $words
     * @param  list<string>  $all  words of the whole text, with repetitions
     * @return list<string>
     */
    public static function counted(array $words, array $all): array
    {
        $times = array_count_values($all);
        foreach ($words as $word) {
            for ($time = 2; preg_match('/^\d/', $word) === 1 && $time <= ($times[$word] ?? 0); $time++) {
                $words[] = $word.'×'.$time;
            }
        }

        return $words;
    }

    private static function plain(string $word): string
    {
        return explode('×', $word)[0];
    }

    /** @return list<string> in small letters; «SuzyDeluxe» and «Suzy Deluxe» are the same two words */
    public static function wordsOf(string $text): array
    {
        return array_values(array_filter(explode(' ', self::words($text)), filled(...)));
    }

    /**
     * The title names a generation, version or year that our model does not: «T14 G2» is not simply «T14».
     *
     * @param  string  $model  our model or its key
     */
    public static function namesAnotherVersion(string $title, string $model): bool
    {
        $words = self::GENERATION;
        preg_match_all(
            '/(?<![\p{L}\d])(?:g(\d{1,2})|'.$words.' ?(\d{1,2})|(\d{1,2})(?:st|nd|rd|th)? ?'.$words.'|(20[12]\d))(?![\p{L}\d])/u',
            self::normalize($title),
            $found,
            PREG_SET_ORDER,
        );
        preg_match_all('/\d+/', $model, $ours);

        return array_diff(array_map(static fn (array $match): string => (string) end($match), $found), $ours[0]) !== [];
    }

    /**
     * The text names exactly this model at least once: «Runner 2026» is «Runner», «Runner 2», «Runner G2» and «Runner Pro» are not.
     * A number behind a colon, a comma or a dash is a result and not a version: «Runner: 1.8» is «Runner».
     *
     * @param  list<string>  $versions  words that make another version of this very model, see wordBehind()
     */
    public static function namesExactly(string $text, string $model, array $versions = []): bool
    {
        $sign = '[:=|;,–—]';
        $text = (string) preg_replace('/(?:(?<!\d)'.$sign.'\s*|'.$sign.'\s+)(?=\d)/u', ' is ', $text);
        $known = implode('', array_map(static fn (string $word): string => '|'.preg_quote($word, '/'), $versions));
        $version = '(?:\d{1,2}|i{2,3}|iv|v|plus|pro|max|mini|lite|lux|ultra'.$known.')';
        $generation = '(?:g\d{1,2}|'.self::GENERATION.' ?(?:\d{1,2}|i{1,3}|iv|v)|\d{1,2}(?:st|nd|rd|th)? ?'.self::GENERATION.')';

        return self::holds($text, $model, '(?! ?(?:'.$version.'|(?:is )?'.$generation.')(?![\p{L}\d])| ?\+)');
    }

    /**
     * The word right behind the whole model: «carbon» in «Runner Carbon, black». On a page known to be about another
     * version it is what makes the version, so no list of such words is kept anywhere. A year is not a version.
     */
    public static function wordBehind(string $name, string $model): ?string
    {
        $found = self::words($model) !== ''
            && preg_match('/'.self::joined($model, ' ').' (?!20[12]\d(?!\d))([\p{L}\d]+)/u', self::normalize($name), $match) === 1;

        return $found && ! in_array($match[1], ['0', '1'], true) ? $match[1] : null;
    }

    private static function holds(string $text, string $words, string $notBefore = ''): bool
    {
        if (self::words($words) === '') {
            return false;
        }

        return preg_match('/'.self::joined($words, ' ').$notBefore.'/u', self::normalize($text)) === 1;
    }

    /** «AirX» is one word here and may be two there, so a change of letter case or to a digit is a border too. */
    private static function words(string $text): string
    {
        return self::normalize((string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})|(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', ' ', $text));
    }

    private static function normalize(string $text): string
    {
        $text = (string) preg_replace('/(?<=\d),(?=\d)/', '.', mb_strtolower(self::readable($text)));

        return trim((string) preg_replace('/(?:[^\p{L}\d+.]|(?<!\d)\.|\.(?!\d))+/u', ' ', $text));
    }

    /** Signs that say something become letters and digits: «Ⅱ», «²», «½», «♀». Without it they would be dropped as a comma is. */
    public static function readable(string $text): string
    {
        $text = str_replace(['™', '®', '©', '♀', '♂'], [' ', ' ', ' ', ' women ', ' men '], $text);

        return Normalizer::normalize((string) preg_replace('/(?<=[\p{L}\d])(?=[\x{00B2}\x{00B3}\x{00B9}\x{00BC}-\x{00BE}\x{2070}-\x{2079}\x{2150}-\x{218B}])/u', ' ', $text), Normalizer::FORM_KC) ?: $text;
    }
}
