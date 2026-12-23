<?php

namespace App\Services\Ai\Keywords;

use App\Services\Ai\DataServiceCheck;

/**
 * Reads the Google Ads search volume answer of DataForSEO (v3/keywords_data/google_ads/search_volume). Every asked
 * phrase gets exactly one state: a phrase the answer does not mention is "not checked", never "passed".
 */
final class SearchVolumeResponse
{
    /** @param array<string, mixed> $response */
    public static function read(array $response, DemandBook $book): void
    {
        foreach ($response['tasks'] ?? [] as $task) {
            $asked = $task['data'] ?? [];
            $location = (int) ($asked['location_code'] ?? 0);
            $language = (string) ($asked['language_code'] ?? '');
            // Errors come with HTTP 200, so the code of each task decides.
            $code = (int) ($task['status_code'] ?? $response['status_code'] ?? 0);
            $failure = $code === 20000 ? null : DataServiceCheck::failure($code);
            $items = [];

            foreach ($failure === null ? ($task['result'] ?? []) : [] as $item) {
                if (is_array($item) && isset($item['keyword'])) {
                    $items[Phrase::normalize((string) $item['keyword'])] = $item;
                }
            }

            foreach ($asked['keywords'] ?? [] as $phrase) {
                $book->put($location, $language, (string) $phrase, match (true) {
                    $failure !== null => Demand::error($failure),
                    default => self::demand($items[Phrase::normalize((string) $phrase)] ?? null),
                });
            }
        }
    }

    /** @param array<string, mixed>|null $item */
    private static function demand(?array $item): Demand
    {
        if ($item === null) {
            return Demand::notChecked();
        }

        $corrected = isset($item['spell']) && $item['spell'] !== '' ? (string) $item['spell'] : null;

        return is_numeric($item['search_volume'] ?? null)
            ? Demand::measured((int) $item['search_volume'], $corrected)
            : Demand::noData($corrected);
    }
}
