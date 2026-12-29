<?php

namespace App\Services\Ai\BuyerVoice;

/** Tells by its letters that a value was left in another language. Two languages with the same letters are not told apart. */
final class ContentScript
{
    /** Languages that are not written in Latin letters. */
    private const OTHER = ['am', 'ar', 'be', 'bg', 'bn', 'el', 'fa', 'gu', 'he', 'hi', 'hy', 'ja', 'ka', 'kk', 'km', 'ko', 'ky', 'lo', 'mk', 'mn', 'mr', 'my', 'ne', 'pa', 'ru', 'si', 'sr', 'ta', 'te', 'tg', 'th', 'uk', 'ur', 'yi', 'zh'];

    public static function fits(string $text, string $language): bool
    {
        $hasLatin = preg_match('/\p{Latin}/u', $text) === 1;
        $hasOther = preg_match('/(?!\p{Latin})\p{L}/u', $text) === 1;
        if (! in_array(explode('-', str_replace('_', '-', $language))[0], self::OTHER, true)) {
            return ! $hasOther || $hasLatin;
        }

        // «ABS», «IP65», «USB-C», «XL» and units after a number are the same everywhere, words are not.
        preg_match_all('/\p{Latin}{3,}/u', (string) preg_replace('/\d\s*\p{Latin}{1,4}(?!\p{Latin})/u', ' ', $text), $words);

        return $hasOther || array_all($words[0], static fn (string $word): bool => mb_strtoupper($word) === $word);
    }
}
