<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceSearch;
use Illuminate\Support\Carbon;
use Throwable;

/** Reads answers of DataForSEO Google Shopping (v3/merchant/google). Nothing missing is made up. */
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
     * Goods of shops in the answer, as short as they are kept.
     *
     * @param  array<string, mixed>  $answer
     * @return list<array{id: ?string, title: string, reviews: int}>
     */
    public static function offers(array $answer): array
    {
        $offers = [];
        foreach (self::items($answer) as $item) {
            foreach ([$item, ...array_filter(is_array($item['items'] ?? null) ? $item['items'] : [], is_array(...))] as $product) {
                $title = trim((string) ($product['title'] ?? ''));
                $id = filled($product['gid'] ?? null) ? (string) $product['gid'] : null;
                if ($title !== '') {
                    $offers[] = [
                        'id' => $id,
                        'title' => mb_substr($title, 0, 500),
                        'reviews' => $id === null ? 0 : (int) ($product['reviews_count'] ?? $product['product_rating']['votes_count'] ?? 0),
                    ];
                }
            }
        }

        return $offers;
    }

    /**
     * The product with most reviews among those that surely are this model, by all titles it has. When there is none, the one most
     * like it, only to be shown.
     *
     * @param  list<array{id: ?string, title: string, reviews: int}>  $offers
     * @return array{id: ?string, title: string, reviews: int, is_sure: bool}|null
     */
    public static function choose(array $offers, VoiceModel $model, BuyerVoiceSearch $by, TitleMatch $match, bool $needsType = false): ?array
    {
        // Somebody here sells other goods under the model, so our own type has to be named exactly.
        $needsType = $needsType || $match->isShared($model, array_values(array_unique(array_column($offers, 'title'))));
        $titles = $reviews = [];
        foreach ($offers as $offer) {
            if ($offer['id'] !== null) {
                $reviews[$offer['id']] = max($offer['reviews'], $reviews[$offer['id']] ?? 0);
            }
            if ($offer['id'] !== null && $model->mentionsBrand($offer['title'])) {
                $titles[$offer['id']][] = $offer['title'];
            }
        }
        $sure = array_map(static fn (array $of): bool => $match->owns($model, array_values(array_unique($of)), $needsType), $titles);
        $best = null;
        foreach ($offers as $offer) {
            if (! ($by === BuyerVoiceSearch::Barcode ? $model->isOfBrand($offer['title']) : $model->isNamedIn($offer['title']))) {
                continue;
            }
            // A lead in reviews never outweighs the model: first it is proven, then the reviews are compared.
            $isSure = ($offer['id'] === null || $sure[$offer['id']]) && $match->of($model, $offer['title'], $needsType) === true;
            $offer['reviews'] = $reviews[$offer['id']] ?? 0;
            if ($best === null || [$isSure, $offer['reviews']] > [$best['is_sure'], $best['reviews']]) {
                $best = [...$offer, 'is_sure' => $isSure];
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
