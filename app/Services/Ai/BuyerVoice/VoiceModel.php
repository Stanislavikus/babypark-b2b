<?php

namespace App\Services\Ai\BuyerVoice;

/** A brand and a model as buyers search for them, and the check that a found title is about the same model. */
final readonly class VoiceModel
{
    /** «A cover for …»: what stands before the brand is an accessory of the model and not the model. */
    private const FOR = '(?:для|до|for|für|do|dla|pro|per|pour|para|voor|pentru|till|til)';

    private const GENERATION = '(?:gen|generation|mk|mark|ver|version|поколение|поколения|покоління|версия|версія)';

    private function __construct(public string $brand, public string $model, public string $key, public ?string $barcode, public bool $isAccessory) {}

    /** @param string|null $name name of the product: tells an accessory of a model from the model itself */
    public static function of(?string $brand, ?string $model, ?string $barcode = null, ?string $name = null): ?self
    {
        $brand = trim((string) $brand);
        $model = trim((string) $model);
        [$brandKey, $modelKey] = [self::words($brand), self::words($model)];

        if ($brandKey === '' || $modelKey === '' || mb_strlen($brandKey.$modelKey) > 160) {
            return null;
        }
        $isAccessory = $name !== null && preg_match('/(?<!\p{L})(?:для|for|für|dla|pour|para|per|voor)(?!\p{L}).*'.preg_quote(self::normalize($brand), '/').'/u', self::normalize($name)) === 1;

        return new self(
            mb_substr($brand, 0, 120),
            mb_substr($model, 0, 160),
            // Reviews of the model itself must not be shown at its bag or cover.
            $brandKey.'|'.$modelKey.($isAccessory ? '#'.$barcode : ''),
            $barcode,
            $isAccessory,
        );
    }

    public function query(): string
    {
        // The model of some shops already begins with the brand.
        return self::holds($this->model, $this->brand) ? $this->model : $this->brand.' '.$this->model;
    }

    /** Both the brand and the whole model must stand in the title; «Air-X», «Air X» and «AirX» are the same. */
    public function isNamedIn(string $title): bool
    {
        return $this->isOfBrand($title) && self::holds($title, $this->model);
    }

    /** Enough for a product found by its barcode: shops spell the model in their own way. */
    public function isOfBrand(string $title): bool
    {
        return self::holds($title, $this->brand)
            && ($this->isAccessory || preg_match('/(?<!\p{L})'.self::FOR.' '.preg_quote(self::normalize($this->brand), '/').'(?!\p{L})/u', self::normalize($title)) !== 1);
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
            && preg_match('/(?<![\p{L}\d])'.self::pattern($model).' (?!20[12]\d(?!\d))([\p{L}\d]+)/u', self::normalize($name), $match) === 1;

        return $found && ! in_array($match[1], ['0', '1'], true) ? $match[1] : null;
    }

    private static function pattern(string $words): string
    {
        return implode(' ?', array_map(static fn (string $part): string => preg_quote($part, '/'), explode(' ', self::words($words))));
    }

    private static function holds(string $text, string $words, string $notBefore = ''): bool
    {
        if (self::words($words) === '') {
            return false;
        }

        return preg_match('/(?<![\p{L}\d])'.self::pattern($words).'(?![\p{L}\d])'.$notBefore.'/u', self::normalize($text)) === 1;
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
