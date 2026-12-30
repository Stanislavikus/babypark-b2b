<?php

namespace App\Services\Ai\Attributes;

use App\Support\Fields\MeasureUnits;
use Pdp\Domain;
use Pdp\Rules;
use Throwable;

/**
 * Decides by code what the observations of a model are worth. Only proven observations count: the page was really read,
 * the quote is in its text, and for a number the quote carries that number. A value is confirmed when the site of the
 * manufacturer states it, or at least two different sites do, and no other value is supported as well. A number is
 * confirmed only when no other number is proven at all, also against the manufacturer (ADR-123). Pages, languages and
 * subdomains of one site count once. What is not proven is kept with the reason and proves nothing.
 */
final class AttributeConsensus
{
    /** The rule in force: the manufacturer, or two sites. */
    public const string PRIMARY_OR_TWO = 'primary_or_two';

    /** Two sites, the manufacturer is one of them like any other. */
    public const string TWO = 'two';

    public const string THREE = 'three';

    /** The choice of the second model when nobody disputes it, also from one site (ADR-120, compared, not in force). */
    public const string UNDISPUTED = 'undisputed';

    /** The choice of the second model when the manufacturer or two sites state it (compared, not in force). */
    public const string CHOSEN_AND_TWO = 'chosen_and_two';

    public const string VERIFIED = 'verified';

    /** The words stand in the extract of a search result; the page itself was not read. */
    public const string EXTRACT = 'extract';

    /** Part of the triples of words of a quote that must stand on the page: a model may drop a word of a long line. */
    private const float SAME_WORDS = 0.8;

    private static ?Rules $suffixes = null;

    public function __construct(private readonly ValueMatcher $matcher) {}

    /**
     * @param  list<AttributeField>  $fields
     * @param  list<array{field: string, value: string, url: string, quote: string}>  $observations
     * @param  array<string, string>  $pages  address => text of the pages the model read, to check the quotes
     * @param  list<string>  $makers  addresses of pages of the manufacturer; another section of its site may belong to another brand
     * @param  array<string, string>  $extracts  address => extract of the search for pages that were not read
     * @return array<string, AttributeFinding> by the code of the field, in the order of the fields
     */
    public function decide(array $fields, array $observations, array $pages = [], array $makers = [], array $extracts = []): array
    {
        $findings = [];

        foreach ($fields as $field) {
            $candidates = $unusable = [];

            foreach ($observations as $observation) {
                if ($observation['field'] !== $field->code || trim($observation['value']) === '') {
                    continue;
                }
                $value = $this->matcher->match($field, $observation['value']);
                if ($value === null) {
                    $unusable[] = [
                        'value' => $observation['value'], 'url' => $observation['url'], 'quote' => $observation['quote'],
                        'reason' => $field->options !== [] ? 'not_in_list' : 'not_a_number',
                    ];

                    continue;
                }
                $proof = $this->proof($field, $value, $observation, $pages, $extracts);
                $isMaker = in_array($observation['url'], $makers, true);
                $candidates[$value] ??= ['value' => $value, 'shown' => $field->options[$value] ?? $value, 'sites' => [], 'maker' => false, 'extract' => false, 'sources' => []];
                $candidates[$value]['sources'][] = ['url' => $observation['url'], 'quote' => $observation['quote'], 'proof' => $proof, 'maker' => $isMaker];
                if ($proof === self::VERIFIED) {
                    $candidates[$value]['sites'] = array_values(array_unique([...$candidates[$value]['sites'], self::site($observation['url'])]));
                    $candidates[$value]['maker'] = $candidates[$value]['maker'] || $isMaker;
                }
                $candidates[$value]['extract'] = $candidates[$value]['extract'] || $proof === self::EXTRACT;
            }

            $candidates = array_values($candidates);
            usort($candidates, static fn (array $a, array $b): int => [$b['maker'], count($b['sites'])] <=> [$a['maker'], count($a['sites'])]);

            $policies = [];
            foreach ([self::PRIMARY_OR_TWO, self::TWO, self::THREE] as $policy) {
                $policies[$policy] = self::judge($field, $candidates, $policy);
            }

            $findings[$field->code] = new AttributeFinding(
                $field->code,
                $policies[self::PRIMARY_OR_TWO]['status'],
                $policies[self::PRIMARY_OR_TWO]['value'],
                $candidates,
                $unusable,
                $policies,
            );
        }

        return $findings;
    }

    /**
     * Adds the choice of the second model with its level, and what the compared rules would take of it.
     *
     * @param  list<AttributeField>  $fields
     * @param  array<string, AttributeFinding>  $findings
     * @param  array<string, string>  $chosen  code of the field => value
     * @return array<string, AttributeFinding>
     */
    public function withChoice(array $fields, array $findings, array $chosen): array
    {
        foreach ($fields as $field) {
            $finding = $findings[$field->code];
            $value = $chosen[$field->code] ?? null;
            $level = $this->level($field, $finding->candidates, $value);
            $taken = static fn (EvidenceLevel ...$levels): array => in_array($level, $levels, true)
                ? ['status' => AttributeFinding::CONFIRMED, 'value' => $value]
                : ['status' => $finding->status === AttributeFinding::CONFIRMED ? AttributeFinding::CONFLICT : $finding->status, 'value' => null];

            $findings[$field->code] = new AttributeFinding(
                $finding->field, $finding->status, $finding->value, $finding->candidates, $finding->unusable,
                [
                    ...$finding->policies,
                    self::UNDISPUTED => $taken(EvidenceLevel::Manufacturer, EvidenceLevel::TwoSites, EvidenceLevel::OneSite),
                    self::CHOSEN_AND_TWO => $taken(EvidenceLevel::Manufacturer, EvidenceLevel::TwoSites),
                ],
                $value, $level,
            );
        }

        return $findings;
    }

    /** @param list<array{value: string, sites: list<string>, maker: bool, extract: bool}> $candidates */
    private function level(AttributeField $field, array $candidates, ?string $value): EvidenceLevel
    {
        $own = array_find($candidates, static fn (array $candidate): bool => $value !== null && (string) $candidate['value'] === $value);
        if ($own === null) {
            return EvidenceLevel::None;
        }
        $stated = self::together($field, $candidates);
        if (count($stated) === 1 && $own['sites'] !== []) {
            $own = [...$stated[0], 'value' => $own['value']];
        }
        $against = $this->against($field, $candidates, $own);

        return match (true) {
            $own['sites'] !== [] && self::numbersDiffer($field, $candidates) => EvidenceLevel::Disputed,
            $own['maker'] && $against < 2 => EvidenceLevel::Manufacturer,
            ! $own['maker'] && count($own['sites']) >= 2 => EvidenceLevel::TwoSites,
            $against > 0 => EvidenceLevel::Disputed,
            $own['sites'] !== [] => EvidenceLevel::OneSite,
            default => EvidenceLevel::Extract,
        };
    }

    /** @param list<array{value: string, sites: list<string>}> $candidates */
    public function isDisputed(AttributeField $field, array $candidates, string $value): bool
    {
        return $this->against($field, $candidates, array_column($candidates, null, 'value')[$value]) > 0;
    }

    /**
     * The most sites that state one other value which cannot be the same said differently.
     *
     * @param  list<array{value: string, sites: list<string>}>  $candidates
     * @param  array{value: string, sites: list<string>}  $own
     */
    private function against(AttributeField $field, array $candidates, array $own): int
    {
        return max(0, ...array_map(
            fn (array $candidate): int => $this->matcher->agree($field, (string) $candidate['value'], (string) $own['value']) ? 0 : count(array_diff($candidate['sites'], $own['sites'])),
            $candidates,
        ));
    }

    /**
     * The same observations under one rule of confirmation, so that rules are compared without a new search.
     * Two values that are both supported well enough are a dispute: a majority does not decide it, more sources do.
     *
     * @param  list<array{value: string, sites: list<string>, maker: bool}>  $candidates
     * @return array{status: string, value: ?string}
     */
    private static function judge(AttributeField $field, array $candidates, string $policy): array
    {
        $stated = self::together($field, $candidates);
        $enough = array_values(array_filter($stated, static fn (array $candidate): bool => match ($policy) {
            self::PRIMARY_OR_TWO => $candidate['maker'] || count($candidate['sites']) >= 2,
            self::TWO => count($candidate['sites']) >= 2,
            default => count($candidate['sites']) >= 3,
        }));

        return match (true) {
            $stated === [] => ['status' => AttributeFinding::MISSING, 'value' => null],
            self::numbersDiffer($field, $candidates) => ['status' => AttributeFinding::CONFLICT, 'value' => null],
            count($enough) === 1 => ['status' => AttributeFinding::CONFIRMED, 'value' => $enough[0]['value']],
            count($stated) === 1 => ['status' => AttributeFinding::SINGLE, 'value' => $stated[0]['value']],
            default => ['status' => AttributeFinding::CONFLICT, 'value' => null],
        };
    }

    /**
     * Different proven numbers: none of them is taken, whoever states them. How close they may be is the tolerance of the
     * field, zero unless a person has set another.
     *
     * @param  list<array{value: string, sites: list<string>}>  $candidates
     */
    private static function numbersDiffer(AttributeField $field, array $candidates): bool
    {
        if (! $field->isNumber() || $field->options !== []) {
            return false;
        }
        $numbers = array_map(floatval(...), array_column(array_filter($candidates, static fn (array $candidate): bool => $candidate['sites'] !== []), 'value'));

        return count($numbers) > 1 && MeasureUnits::differencePercent(min($numbers), max($numbers)) > $field->tolerance;
    }

    /**
     * Numbers within the tolerance of the field are one value, stated by all their sites; the best supported one is kept.
     *
     * @param  list<array{value: string, sites: list<string>, maker: bool}>  $candidates
     * @return list<array{value: string, sites: list<string>, maker: bool}>
     */
    private static function together(AttributeField $field, array $candidates): array
    {
        $stated = array_values(array_filter($candidates, static fn (array $candidate): bool => $candidate['sites'] !== []));
        if (count($stated) < 2 || ! $field->isNumber() || $field->options !== [] || self::numbersDiffer($field, $stated)) {
            return $stated;
        }

        return [[...$stated[0], 'sites' => array_values(array_unique(array_merge(...array_column($stated, 'sites')))), 'maker' => in_array(true, array_column($stated, 'maker'), true)]];
    }

    /**
     * One site is one registered domain: `uk.shop.example`, `m.shop.example` and `www.shop.example` are the same shop,
     * `one.co.uk` and `two.co.uk` are not. The public suffix list tells where the registered name starts.
     */
    public static function site(string $url): string
    {
        $host = mb_strtolower((string) parse_url(trim($url), PHP_URL_HOST));
        if ($host === '') {
            return '';
        }

        try {
            self::$suffixes ??= Rules::fromPath(dirname(__DIR__, 4).'/resources/data/public_suffix_list.dat');
            $registered = self::$suffixes->resolve(Domain::fromIDNA2008($host))->registrableDomain()->toString();
        } catch (Throwable) {
            $registered = '';
        }

        return $registered !== '' ? $registered : (string) preg_replace('/^www\./', '', $host);
    }

    /**
     * Why an observation counts or does not. A model can name a page it never read, quote words that are not there, or
     * give a number the quote does not carry; none of that is evidence.
     *
     * @param  array{url: string, quote: string}  $observation
     * @param  array<string, string>  $pages
     * @param  array<string, string>  $extracts
     */
    private function proof(AttributeField $field, string $value, array $observation, array $pages, array $extracts): string
    {
        $text = $pages[$observation['url']] ?? $extracts[$observation['url']] ?? '';
        $quote = ValueMatcher::words($observation['quote']);

        return match (true) {
            $text === '' => 'page_not_read',
            $quote === '' => 'no_quote',
            ! self::stands($quote, $text) => 'quote_not_on_page',
            // Zero is mostly said in words («from birth»): whether they mean it is a question for the second model.
            $field->isNumber() && $field->options === [] && (float) $value !== 0.0 && ! $this->matcher->numberIsIn($field, $value, $observation['quote']) => 'value_not_in_quote',
            default => isset($pages[$observation['url']]) ? self::VERIFIED : self::EXTRACT,
        };
    }

    /** @param string $quote only its words */
    private static function stands(string $quote, string $text): bool
    {
        $text = ' '.ValueMatcher::words($text).' ';
        if (str_contains($text, " {$quote} ")) {
            return true;
        }
        $words = explode(' ', $quote);
        $triples = max(0, count($words) - 2);
        $found = 0;
        for ($first = 0; $first < $triples; $first++) {
            $found += (int) str_contains($text, ' '.implode(' ', array_slice($words, $first, 3)).' ');
        }

        return $triples > 1 && $found >= self::SAME_WORDS * $triples;
    }
}
