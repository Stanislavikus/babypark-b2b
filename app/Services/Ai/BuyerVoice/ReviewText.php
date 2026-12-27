<?php

namespace App\Services\Ai\BuyerVoice;

use App\Models\BuyerVoiceRecord;
use Illuminate\Support\Collection;
use Normalizer;

/** Compares texts of reviews without AI. */
final class ReviewText
{
    /** Two short reviews may be alike by chance: only the same text is a repeat. */
    private const LONG_WORDS = 8;

    /** Share of common words, in percent, that makes two long reviews one. */
    private const SAME_PERCENT = 85;

    /** Letters and digits only: spaces, line breaks, marks, smiles and the way of writing a letter do not matter. */
    public static function plain(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;

        return trim((string) preg_replace('/[^\p{L}\p{M}\d]+/u', ' ', mb_strtolower($text)));
    }

    /**
     * One buyer often leaves one text in several shops: it counts once.
     *
     * @param  Collection<int, BuyerVoiceRecord>  $reviews
     * @return Collection<int, BuyerVoiceRecord>
     */
    public static function different(Collection $reviews): Collection
    {
        $kept = [];
        $result = collect();
        foreach ($reviews as $review) {
            $words = array_unique(explode(' ', $plain = self::plain($review->text)));
            if (! array_any($kept, static fn (array $other): bool => $other[0] === $plain || self::isSame($other[1], $words))) {
                $kept[] = [$plain, $words];
                $result->push($review);
            }
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $a
     * @param  array<int, string>  $b
     */
    private static function isSame(array $a, array $b): bool
    {
        return min(count($a), count($b)) >= self::LONG_WORDS
            && count(array_intersect($a, $b)) * 100 >= count(array_unique([...$a, ...$b])) * self::SAME_PERCENT;
    }
}
