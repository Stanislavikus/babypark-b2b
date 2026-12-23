<?php

namespace App\Services\Ai\Keywords;

use Carbon\CarbonInterface;

/**
 * Plans demand requests of one workspace before any of them is paid: phrases of several products are merged, repeats
 * and fresh answers are left out, the rest is cut into requests the service accepts. It sends nothing.
 */
final readonly class DemandRequestPlan
{
    public const SOURCE = 'google_ads';

    private const MAX_PHRASES = 1000;

    private const MAX_LENGTH = 80;

    private const MAX_WORDS = 10;

    /**
     * @param  list<array{location_code: int, language_code: string, keywords: list<string>}>  $requests
     * @param  list<string>  $rejected  phrases the service does not accept
     */
    private function __construct(public array $requests, public int $phrases, public int $reused, public array $rejected) {}

    /**
     * @param  iterable<array{phrase: string, language: string}>  $phrases  of any number of products
     * @param  array<string, CarbonInterface>  $checkedAt  time of the known answers by freshnessKey()
     */
    public static function make(iterable $phrases, KeywordSettings $settings, array $checkedAt = []): self
    {
        $wanted = $rejected = [];
        $reused = 0;
        $freshSince = now()->subDays($settings->demandMaxAgeDays);

        foreach ($phrases as ['phrase' => $text, 'language' => $language]) {
            $phrase = Phrase::of($text);

            if (isset($wanted[$language][$phrase->text]) || isset($rejected[$phrase->text])) {
                continue;
            }
            if ($phrase->words === [] || mb_strlen($phrase->text) > self::MAX_LENGTH || count($phrase->words) > self::MAX_WORDS) {
                $rejected[$phrase->text] = $phrase->text;

                continue;
            }
            $fresh = $checkedAt[self::freshnessKey($settings->locationCode(), $language, $phrase->text)] ?? null;
            $wanted[$language][$phrase->text] = $isWanted = $fresh === null || $fresh->lt($freshSince);
            $reused += $isWanted ? 0 : 1;
        }

        $requests = [];
        $count = 0;
        foreach ($wanted as $language => $byPhrase) {
            $toAsk = array_map(strval(...), array_keys(array_filter($byPhrase)));
            $count += count($toAsk);
            foreach (array_chunk($toAsk, self::MAX_PHRASES) as $chunk) {
                $requests[] = [
                    'location_code' => $settings->locationCode(),
                    'language_code' => (string) $language,
                    'keywords' => $chunk,
                ];
            }
        }

        return new self($requests, $count, $reused, array_values($rejected));
    }

    /** An answer may be reused only for the same source, country, language and phrase. */
    public static function freshnessKey(int $locationCode, string $language, string $phrase): string
    {
        return implode('|', [self::SOURCE, $locationCode, $language, Phrase::normalize($phrase)]);
    }
}
