<?php

namespace App\Services\Ai\Keywords;

use App\Enums\AiDemandState;
use App\Enums\AiKeywordDecision;
use App\Enums\AiKeywordReason;
use App\Enums\AiSearchIntent;

/**
 * Chooses the phrases of one product and explains every decision. Rules only, no AI and no requests: the same input
 * always gives the same result, so two versions of the settings can be compared.
 */
final class KeywordSelector
{
    public const SOURCE_COMPETITORS = 'competitors';

    /** Contacts, addresses of sites and article numbers are never a search phrase, in any shop or language. */
    private const NOISE = '/(?:https?:|www\.|@|#|\+?\d[\d\s().-]{8,}\d|(?<![\p{L}])\d{6,}(?![\p{L}]))/u';

    /** @param list<array{phrase: string, language: string, source: string}> $candidates */
    public function select(KeywordProduct $product, array $candidates, DemandBook $demand, KeywordSettings $settings): KeywordResult
    {
        $rows = $seen = [];

        foreach ($candidates as $candidate) {
            $phrase = Phrase::of($candidate['phrase']);
            $key = $candidate['language'].'|'.implode(' ', $phrase->words);
            $row = $this->judge($phrase, $candidate, $product, $demand, $settings);
            $first = $seen[$key] ?? null;

            if ($first !== null && $rows[$first]->reason === AiKeywordReason::SourceOff && $row->reason !== AiKeywordReason::SourceOff) {
                // A source that is off must not hide the same phrase from a source that is on.
                $rows[$first] = $rows[$first]->with(AiKeywordDecision::Removed, AiKeywordReason::Duplicate);
                $first = null;
            }

            $seen[$key] = $first ?? count($rows);
            $rows[] = $first === null ? $row : $row->with(AiKeywordDecision::Removed, AiKeywordReason::Duplicate);
        }

        $rows = $this->group($rows, $settings);
        $main = [];
        foreach ($settings->languages as $language) {
            $main[$language] = $this->mainPhrase($rows, $language, $product);
        }
        $removed = static fn (AiKeywordReason ...$reasons): int => count(array_filter(
            $rows,
            static fn (KeywordRow $row): bool => in_array($row->reason, $reasons, true),
        ));
        $selected = array_filter($rows, static fn (KeywordRow $row): bool => $row->decision === AiKeywordDecision::Selected);
        $funnel = ['found' => count($rows), 'unique' => count($rows) - $removed(AiKeywordReason::Duplicate)];
        $funnel['relevant'] = $funnel['unique'] - $removed(
            AiKeywordReason::Noise, AiKeywordReason::LanguageOff, AiKeywordReason::SourceOff, AiKeywordReason::StopWord,
            AiKeywordReason::ForeignBrand, AiKeywordReason::ForeignModel, AiKeywordReason::Irrelevant,
            AiKeywordReason::CategoryPage, AiKeywordReason::OtherVariant,
        );
        $funnel['demanded'] = $funnel['relevant'] - $removed(AiKeywordReason::ZeroDemand, AiKeywordReason::LowDemand);
        $funnel['selected'] = count($selected);

        return new KeywordResult(
            rows: $rows,
            funnel: $funnel,
            mainPhrases: $main,
            conflicts: $this->conflicts(array_filter($main) ?: [$product->name], $product, $settings),
            measured: count(array_filter($selected, static fn (KeywordRow $row): bool => $row->demand->state->isMeasured())),
        );
    }

    /** @param array{phrase: string, language: string, source: string} $candidate */
    private function judge(Phrase $phrase, array $candidate, KeywordProduct $product, DemandBook $demand, KeywordSettings $settings): KeywordRow
    {
        $intent = $this->intent($phrase, $settings);
        $known = $demand->find($settings->locationCode(), $candidate['language'], $phrase->text);
        $namesModel = $phrase->containsAny($product->models);
        [$decision, $reason] = $this->decide($phrase, $candidate, $product, $settings, $intent, $known, $namesModel);

        return new KeywordRow($phrase->text, $candidate['language'], $known, $intent, $decision, $reason, $namesModel, $phrase->containsAnyForm($product->types));
    }

    /**
     * @param  array{phrase: string, language: string, source: string}  $candidate
     * @return array{AiKeywordDecision, AiKeywordReason}
     */
    private function decide(
        Phrase $phrase,
        array $candidate,
        KeywordProduct $product,
        KeywordSettings $settings,
        AiSearchIntent $intent,
        Demand $demand,
        bool $namesModel,
    ): array {
        $removed = static fn (AiKeywordReason $reason): array => [AiKeywordDecision::Removed, $reason];
        $comparesThisModel = $namesModel && $intent === AiSearchIntent::Compare;
        $namesType = $phrase->containsAnyForm($product->types);
        $namesBrand = $phrase->containsAny($product->brands);

        $refusal = match (true) {
            $phrase->words === [], preg_match(self::NOISE, $phrase->text) === 1 => AiKeywordReason::Noise,
            ! in_array($candidate['language'], $settings->languages, true) => AiKeywordReason::LanguageOff,
            in_array($phrase->text, $settings->alwaysKeep, true) => null,
            ! $settings->competitorPhrases && $candidate['source'] === self::SOURCE_COMPETITORS => AiKeywordReason::SourceOff,
            $phrase->containsAnyForm($settings->stopWords) => AiKeywordReason::StopWord,
            $settings->removeForeignBrands && ! $comparesThisModel
                && $phrase->containsAny($this->foreignBrands($product, $settings)) => AiKeywordReason::ForeignBrand,
            ! $comparesThisModel && $phrase->containsAny($product->otherModels) => AiKeywordReason::ForeignModel,
            ! $namesModel && ! $namesType && ! $namesBrand => AiKeywordReason::Irrelevant,
            default => null,
        };

        if ($refusal !== null) {
            return $removed($refusal);
        }
        if (in_array($phrase->text, $settings->alwaysKeep, true)) {
            return [AiKeywordDecision::Selected, AiKeywordReason::Exception];
        }
        if ($phrase->containsAnyForm($product->otherVariantValues)) {
            return [AiKeywordDecision::OtherPage, AiKeywordReason::OtherVariant];
        }
        // A product without a model has nothing more exact than its type, so such phrases are its own.
        if ($product->models !== [] && ! $namesModel && ! $settings->useCategoryPhrases) {
            return [AiKeywordDecision::OtherPage, AiKeywordReason::CategoryPage];
        }
        // Only a measured demand can remove a phrase. No data, no check and an error are not a zero.
        if ($demand->state === AiDemandState::Zero && $settings->minDemand > 0) {
            return $removed(AiKeywordReason::ZeroDemand);
        }
        if ($demand->state === AiDemandState::Known && $demand->volume < $settings->minDemand) {
            return $removed(AiKeywordReason::LowDemand);
        }
        if ($intent !== AiSearchIntent::Product && ! in_array($intent, $settings->intents, true)) {
            return $intent === AiSearchIntent::Learn
                ? [AiKeywordDecision::Faq, AiKeywordReason::Question]
                : $removed(AiKeywordReason::IntentOff);
        }

        return [AiKeywordDecision::Selected, match (true) {
            ! $demand->state->isMeasured() => AiKeywordReason::KeptWithoutDemand,
            $namesModel => AiKeywordReason::ExactModel,
            default => AiKeywordReason::TypeOfProduct,
        }];
    }

    private function intent(Phrase $phrase, KeywordSettings $settings): AiSearchIntent
    {
        // "чи можна ..." is a question although "чи" alone compares.
        $questionPhrases = array_filter($settings->questionWords, static fn (string $words): bool => str_contains($words, ' '));

        return match (true) {
            $phrase->containsAny($questionPhrases) => AiSearchIntent::Learn,
            $phrase->containsAny($settings->compareWords) => AiSearchIntent::Compare,
            $phrase->containsAny($settings->questionWords) => AiSearchIntent::Learn,
            $phrase->containsAnyForm($settings->buyWords) => AiSearchIntent::Buy,
            default => AiSearchIntent::Product,
        };
    }

    /**
     * A brand the product carries itself is never foreign, whatever the dictionaries say.
     *
     * @return list<string>
     */
    private function foreignBrands(KeywordProduct $product, KeywordSettings $settings): array
    {
        $own = array_map(Phrase::normalize(...), $product->brands);

        return array_values(array_filter(
            [...$product->otherBrands, ...$settings->foreignBrands],
            static fn (string $brand): bool => ! in_array(Phrase::normalize($brand), $own, true),
        ));
    }

    /**
     * @param  list<KeywordRow>  $rows
     * @return list<KeywordRow>
     */
    private function group(array $rows, KeywordSettings $settings): array
    {
        $leaders = $keys = [];

        foreach ($rows as $i => $row) {
            if ($row->decision !== AiKeywordDecision::Selected) {
                continue;
            }
            $keys[$i] = $settings->mergeSimilar
                ? $row->language.'|'.Phrase::of($row->phrase)->similarityKey($settings->buyWords)
                : (string) $i;
            $leader = $leaders[$keys[$i]] ?? null;
            if ($leader === null || self::rank($row) > self::rank($leader)) {
                $leaders[$keys[$i]] = $row;
            }
        }

        foreach ($keys as $i => $key) {
            $rows[$i] = $rows[$i]->with(group: $leaders[$key]->phrase);
        }

        return $rows;
    }

    /** @param list<KeywordRow> $rows */
    private function mainPhrase(array $rows, string $language, KeywordProduct $product): ?string
    {
        $best = null;

        foreach ($rows as $row) {
            $isCandidate = $row->decision === AiKeywordDecision::Selected
                && $row->language === $language
                && in_array($row->intent, [AiSearchIntent::Product, AiSearchIntent::Buy], true)
                && ($row->namesModel || $product->models === []);
            if ($isCandidate && ($best === null || self::rank($row) > self::rank($best))) {
                $best = $row;
            }
        }

        return $best?->phrase;
    }

    /** @return list<int> compared element by element: demand, a named product type, a plain name before "buy ...", length */
    private static function rank(KeywordRow $row): array
    {
        return [$row->demand->volume ?? 0, $row->namesType ? 1 : 0, $row->intent === AiSearchIntent::Product ? 1 : 0, -mb_strlen($row->phrase)];
    }

    /**
     * The same main phrase on two pages is a warning, not a ban: variants, bundles and categories may share it.
     *
     * @param  array<string>  $main
     * @return list<array{phrase: string, product: string, relation: string}>
     */
    private function conflicts(array $main, KeywordProduct $product, KeywordSettings $settings): array
    {
        $key = static fn (string $phrase): string => Phrase::of($phrase)->similarityKey($settings->buyWords);
        $keys = array_map($key, $main);

        return array_values(array_filter(
            $product->takenPhrases,
            static fn (array $taken): bool => in_array($key($taken['phrase']), $keys, true),
        ));
    }
}
