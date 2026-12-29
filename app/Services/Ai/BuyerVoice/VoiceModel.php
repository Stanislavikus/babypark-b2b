<?php

namespace App\Services\Ai\BuyerVoice;

/** A brand and a model as buyers search for them, and the check that a found title is about the same model. */
final readonly class VoiceModel
{
    /** «A cover for …»: what stands before the brand is an accessory of the model and not the model. */
    private const FOR = '(?:для|до|for|für|do|dla|pro|per|pour|para|voor|pentru|till|til)';

    private function __construct(public string $brand, public string $model, public string $key, public ?string $barcode, public bool $isAccessory, public ?string $name = null) {}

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
            $name,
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

    /** The brand stands in the title, and not as the goods an accessory is for. */
    public function isOfBrand(string $title): bool
    {
        return self::holds($title, $this->brand)
            && ($this->isAccessory || preg_match('/(?<!\p{L})'.self::FOR.' '.preg_quote(self::normalize($this->brand), '/').'(?!\p{L})/u', self::normalize($title)) !== 1);
    }

    /**
     * Words of a title behind the model, in their letters. A word is apart when a bracket, a comma or a dash stands before it.
     *
     * @return list<array{word: string, is_apart: bool}>|null null when the title does not name the whole model
     */
    public function after(string $title): ?array
    {
        $parts = $this->around($title);

        return $parts === null ? null : self::tokens($parts[1]);
    }

    /** The word right before the model, in small letters. */
    public function before(string $title): ?string
    {
        $tokens = self::tokens($this->around($title)[0] ?? '');

        return $tokens === [] ? null : mb_strtolower(end($tokens)['word']);
    }

    /** @return list<array{word: string, is_apart: bool}> */
    public static function tokens(string $text): array
    {
        preg_match_all('/([^\p{L}\d+]*)([\p{L}\d]+|\+)/u', $text, $found, PREG_SET_ORDER);

        return array_map(static fn (array $token): array => [
            'word' => $token[2],
            'is_apart' => preg_match('~[(\[;|/:!?]|[,.](?=\s)|\s[-–—]+\s~u', $token[1]) === 1 || ($token[2] === '+' && $token[1] !== ''),
        ], $found);
    }

    /** @return array{string, string}|null what stands before and behind the model */
    private function around(string $title): ?array
    {
        $words = implode('[^\p{L}\d+]*', array_map(static fn (string $part): string => preg_quote($part, '/'), explode(' ', self::words($this->model))));
        $parts = preg_split('/(?<![\p{L}\d])'.$words.'(?![\p{L}\d])/iu', $title, 2);

        return is_array($parts) && count($parts) === 2 ? $parts : null;
    }

    /**
     * The title names a generation, version or year that our model does not: «T14 G2» is not simply «T14».
     *
     * @param  string  $model  our model or its key
     */
    public static function namesAnotherVersion(string $title, string $model): bool
    {
        $words = '(?:gen|generation|mk|mark|ver|version|поколение|поколения|покоління|версия|версія)';
        preg_match_all(
            '/(?<![\p{L}\d])(?:g(\d{1,2})|'.$words.' ?(\d{1,2})|(\d{1,2})(?:st|nd|rd|th)? ?'.$words.'|(20[12]\d))(?![\p{L}\d])/u',
            self::normalize($title),
            $found,
            PREG_SET_ORDER,
        );
        preg_match_all('/\d+/', $model, $ours);

        return array_diff(array_map(static fn (array $match): string => (string) end($match), $found), $ours[0]) !== [];
    }

    private static function holds(string $text, string $words): bool
    {
        $pattern = implode(' ?', array_map(
            static fn (string $part): string => preg_quote($part, '/'),
            explode(' ', self::words($words)),
        ));

        return preg_match('/(?<![\p{L}\d])'.$pattern.'(?![\p{L}\d])/u', self::normalize($text)) === 1;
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
