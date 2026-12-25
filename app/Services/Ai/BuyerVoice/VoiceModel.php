<?php

namespace App\Services\Ai\BuyerVoice;

/** A brand and a model as buyers search for them, and the check that a found title is about the same model. */
final readonly class VoiceModel
{
    private function __construct(public string $brand, public string $model, public string $key) {}

    public static function of(?string $brand, ?string $model): ?self
    {
        $brand = trim((string) $brand);
        $model = trim((string) $model);
        [$brandKey, $modelKey] = [self::words($brand), self::words($model)];

        return $brandKey === '' || $modelKey === '' || mb_strlen($brandKey.$modelKey) > 180
            ? null
            : new self(mb_substr($brand, 0, 120), mb_substr($model, 0, 160), $brandKey.'|'.$modelKey);
    }

    public function query(): string
    {
        // The model of some shops already begins with the brand.
        return self::holds($this->model, $this->brand) ? $this->model : $this->brand.' '.$this->model;
    }

    /** Both the brand and the whole model must stand in the title; «Air-X», «Air X» and «AirX» are the same. */
    public function isNamedIn(string $title): bool
    {
        return self::holds($title, $this->brand) && self::holds($title, $this->model);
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
