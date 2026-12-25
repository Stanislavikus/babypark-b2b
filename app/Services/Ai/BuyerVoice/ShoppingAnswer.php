<?php

namespace App\Services\Ai\BuyerVoice;

use Illuminate\Support\Carbon;
use Throwable;

/** Reads answers of DataForSEO Google Shopping (v3/merchant/google) and of Serper. Nothing missing is made up. */
final class ShoppingAnswer
{
    /** Codes of a task that is still in the queue. */
    private const WAITING = [20100, 40601, 40602];

    /** The request was served and there is nothing to show. */
    public const NOTHING = 40102;

    /** @param array<string, mixed> $answer */
    public static function isWaiting(array $answer): bool
    {
        return in_array(self::code($answer), self::WAITING, true);
    }

    /** @param array<string, mixed> $answer */
    public static function code(array $answer): int
    {
        return (int) ($answer['tasks'][0]['status_code'] ?? 0);
    }

    /**
     * The product with most reviews among those that surely are this model.
     *
     * @param  array<string, mixed>  $answer
     * @return array{id: ?string, title: string, reviews: int}|null
     */
    public static function product(array $answer, VoiceModel $model): ?array
    {
        $best = null;
        foreach (self::items($answer) as $item) {
            foreach ([$item, ...(is_array($item['items'] ?? null) ? $item['items'] : [])] as $product) {
                $title = is_array($product) ? (string) ($product['title'] ?? '') : '';
                if ($title === '' || ! $model->isNamedIn($title)) {
                    continue;
                }
                $id = filled($product['gid'] ?? null) ? (string) $product['gid'] : null;
                $found = [
                    'id' => $id,
                    'title' => mb_substr($title, 0, 500),
                    'reviews' => $id === null ? 0 : (int) ($product['reviews_count'] ?? $product['product_rating']['votes_count'] ?? 0),
                ];
                $best = $best === null || $found['reviews'] > $best['reviews'] ? $found : $best;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return list<array<string, mixed>> attributes of records
     */
    public static function reviews(array $answer): array
    {
        $reviews = [];
        foreach (self::items($answer) as $item) {
            $text = trim((string) ($item['review_text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $rating = $item['rating'] ?? null;
            $source = self::text($item['provided_by'] ?? null, 191);
            $reviews[] = [
                'text' => $text,
                'title' => self::text($item['title'] ?? null, 500),
                'rating' => is_numeric($rating['value'] ?? null) ? $rating['value'] : null,
                'rating_max' => is_numeric($rating['value'] ?? null) && is_numeric($rating['rating_max'] ?? null) ? $rating['rating_max'] : null,
                'source_name' => $source,
                'source_url' => self::url($item['url'] ?? null),
                'published_at' => self::date($item['publication_date'] ?? null),
                'fingerprint' => hash('sha256', $source."\0".mb_strtolower($text)),
            ];
        }

        return $reviews;
    }

    /**
     * Only the question is kept: an answer comes from confirmed data of the product, never from another site.
     *
     * @param  array<string, mixed>  $answer
     * @return list<array<string, mixed>> attributes of records
     */
    public static function questions(array $answer): array
    {
        $questions = [];
        foreach ($answer['peopleAlsoAsk'] ?? [] as $row) {
            $text = trim((string) ($row['question'] ?? ''));
            if ($text === '') {
                continue;
            }
            $url = self::url($row['link'] ?? null);
            $questions[] = [
                'text' => $text,
                'source_name' => $url === null ? null : self::text(parse_url($url, PHP_URL_HOST), 191),
                'source_url' => $url,
                'fingerprint' => hash('sha256', mb_strtolower($text)),
            ];
        }

        return $questions;
    }

    /** @return list<array<string, mixed>> */
    private static function items(array $answer): array
    {
        return array_values(array_filter($answer['tasks'][0]['result'][0]['items'] ?? [], is_array(...)));
    }

    private static function text(mixed $value, int $length): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $length) : null;
    }

    private static function url(mixed $value): ?string
    {
        return is_string($value) && preg_match('#^https?://#i', $value) === 1 ? $value : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->utc() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
