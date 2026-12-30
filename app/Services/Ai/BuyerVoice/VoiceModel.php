<?php

namespace App\Services\Ai\BuyerVoice;

/** A brand and a model as buyers search for them, and the check that a found title is about the same model. */
final readonly class VoiceModel
{
    /** «A cover for …»: what stands before the brand is an accessory of the model and not the model. */
    private const FOR = '(?:для|до|for|für|do|dla|pro|per|pour|para|voor|pentru|till|til)';

    private const GENERATION = '(?:gen|generation|mk|mark|ver|version|поколение|поколения|покоління|версия|версія)';

    /**
     * @param  string  $model  as the card has it, sometimes shorter than the name of the product
     * @param  string  $full  the model with every word of the name that nothing explains: «Air-Z Plus»
     * @param  string  $shortKey  brand and model of the card only: different goods may share it
     * @param  list<string>  $codes  our article numbers and barcodes
     * @param  list<string>  $colors  colours of our product
     * @param  string|null  $type  type of goods in the dictionary of the shop
     * @param  string  $goods  the type and words of the kind of goods in front of the brand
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
    ) {}

    /**
     * @param  string|null  $name  name of the product: tells an accessory of a model from the model itself
     * @param  list<string>  $codes
     * @param  list<string>  $colors
     */
    public static function of(?string $brand, ?string $model, ?string $barcode = null, ?string $name = null, array $codes = [], array $colors = []): ?self
    {
        $brand = trim((string) $brand);
        $model = trim((string) $model);
        [$brandKey, $modelKey] = [self::words($brand), self::words($model)];

        if ($brandKey === '' || $modelKey === '' || mb_strlen($brandKey.$modelKey) > 160) {
            return null;
        }
        $isAccessory = $name !== null && preg_match('/(?<!\p{L})(?:для|for|für|dla|pour|para|per|voor)(?!\p{L}).*'.preg_quote(self::normalize($brand), '/').'/u', self::normalize($name)) === 1;

        // Reviews of the model itself must not be shown at its bag or cover.
        $key = $brandKey.'|'.$modelKey.($isAccessory ? '#'.$barcode : '');
        $model = mb_substr($model, 0, 160);

        return new self(mb_substr($brand, 0, 120), $model, $model, $key, $key, $barcode, $isAccessory, $name, $codes, $colors);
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
        $full = implode(' ', [$this->model, ...$words]);
        [$short, $accessory] = [...explode('#', $this->shortKey, 2), ''];
        $goods = implode(' ', array_filter([$type, ...$kind], filled(...)));
        $key = implode(' ', [$short, ...$words]);
        $key .= rtrim('#'.implode('#', array_filter([$accessory, $goods], filled(...))), '#');

        return mb_strlen($full) > 160 || mb_strlen($key) > 191
            ? null
            : new self($this->brand, $this->model, $full, $key, $this->shortKey, $this->barcode, $this->isAccessory, $this->name, $this->codes, $this->colors, $type, $goods);
    }

    /** Another card of the same model: its colours and numbers are ours as well, whichever card comes first. */
    public function and(self $other): self
    {
        return new self(
            $this->brand, $this->model, $this->full, $this->key, $this->shortKey, $this->barcode ?? $other->barcode, $this->isAccessory, $this->name,
            array_values(array_unique([...$this->codes, ...$other->codes])), array_values(array_unique([...$this->colors, ...$other->colors])), $this->type, $this->goods,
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
            $text = (string) preg_replace(self::pattern($words), ' ', $text);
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
        return '/(?<![\p{L}\d])'.implode('[^\p{L}\d+]*', array_map(static fn (string $part): string => preg_quote($part, '/'), self::wordsOf($words))).'(?![\p{L}\d])/iu';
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
            && preg_match('/(?<![\p{L}\d])'.self::together($model).' (?!20[12]\d(?!\d))([\p{L}\d]+)/u', self::normalize($name), $match) === 1;

        return $found && ! in_array($match[1], ['0', '1'], true) ? $match[1] : null;
    }

    private static function together(string $words): string
    {
        return implode(' ?', array_map(static fn (string $part): string => preg_quote($part, '/'), explode(' ', self::words($words))));
    }

    private static function holds(string $text, string $words, string $notBefore = ''): bool
    {
        if (self::words($words) === '') {
            return false;
        }

        return preg_match('/(?<![\p{L}\d])'.self::together($words).'(?![\p{L}\d])'.$notBefore.'/u', self::normalize($text)) === 1;
    }

    /** «AirX» is one word here and may be two there, so a change of letter case or to a digit is a border too. */
    private static function words(string $text): string
    {
        return self::normalize((string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})|(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', ' ', $text));
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\d+]+/u', ' ', mb_strtolower($text)));
    }
}
