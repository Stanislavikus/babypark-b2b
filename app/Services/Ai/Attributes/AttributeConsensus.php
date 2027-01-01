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
 * confirmed only when no other number is proven at all, also against the manufacturer (ADR-124). Pages, languages and
 * subdomains of one site count once. What is not proven is kept with the reason and proves nothing.
 */
final class AttributeConsensus
{
    /** The rule in force: the manufacturer, or two sites. */
    public const string PRIMARY_OR_TWO = 'primary_or_two';

    /** Two sites, the manufacturer is one of them like any other. */
    public const string TWO = 'two';

    public const string THREE = 'three';

    /** The choice of the second model when nobody disputes it, also from one site (ADR-121, compared, not in force). */
    public const string UNDISPUTED = 'undisputed';

    /** The choice of the second model when the manufacturer or two sites state it (compared, not in force). */
    public const string CHOSEN_AND_TWO = 'chosen_and_two';

    /**
     * The manufacturer; without it the value clearly more sites state than all others together; one site when nobody says otherwise.
     * Different numbers stay a question, as ADR-124 says; the value the sites support best is only offered (ADR-126, compared, not in force).
     */
    public const string BEST_SUPPORTED = 'best_supported';

    /**
     * The same, and a site that states two different numbers for one characteristic proves neither of them and disputes nothing;
     * two other sites have to agree. Not for safety (ADR-128, compared, not in force).
     */
    public const string CLEAR_SITES = 'clear_sites';

    /** How many times more sites the taken value needs than all other values together. */
    public const float AHEAD = 1.5;

    /** How unlikely it must be that a feature is there and nobody mentions it. */
    private const float UNLIKELY = 0.05;

    /** How often one site alone must have been right with an answer before its word is enough. */
    private const float TRUSTED = 0.97;

    public const string VERIFIED = 'verified';

    /** The words stand in the extract of a search result; the page itself was not read. */
    public const string EXTRACT = 'extract';

    /** The number stands on the page, but the page does not say that it belongs to the part the field is about. */
    public const string UNNAMED = 'part_not_named';

    /** The words stand on the page and do not say the answer that was concluded from them. */
    public const string NOT_SAID = 'not_said';

    /** Nobody has looked yet whether the words say the answer. */
    public const string NOT_CHECKED = 'not_checked';

    private static ?Rules $suffixes = null;

    public function __construct(private readonly ValueMatcher $matcher, private readonly EvidenceReader $reader = new EvidenceReader) {}

    /**
     * @param  list<AttributeField>  $fields
     * @param  list<array{field: string, value: string, url: string, quote: string, proof?: string, is_said?: bool|null}>  $observations  `proof` is known for a page of an earlier search
     * @param  array<string, string>  $pages  address => text of the pages the model read, to check the quotes
     * @param  list<string>  $makers  addresses of pages of the manufacturer; another section of its site may belong to another brand
     * @param  array<string, string>  $extracts  address => extract of the search for pages that were not read
     * @param  string  $rule  what is taken without a person: the rule in force, or the one that is compared with it
     * @return array<string, AttributeFinding> by the code of the field, in the order of the fields
     */
    public function decide(array $fields, array $observations, array $pages = [], array $makers = [], array $extracts = [], string $rule = self::PRIMARY_OR_TWO): array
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
                $proof = $observation['proof'] ?? $this->proof($field, $value, $observation, $pages, $extracts);
                if (array_key_exists('is_said', $observation) && $observation['is_said'] !== true && in_array($proof, [self::VERIFIED, self::UNNAMED], true)) {
                    $proof = $observation['is_said'] === false ? self::NOT_SAID : self::NOT_CHECKED;
                }
                $isMaker = in_array($observation['url'], $makers, true);
                $candidates[$value] ??= ['value' => $value, 'shown' => $field->options[$value] ?? $value, 'sites' => [], 'named' => [], 'maker' => false, 'extract' => false, 'sources' => []];
                $candidates[$value]['sources'][] = ['url' => $observation['url'], 'quote' => $observation['quote'], 'proof' => $proof, 'maker' => $isMaker];
                if ($proof === self::VERIFIED || $proof === self::UNNAMED) {
                    $candidates[$value]['sites'] = array_values(array_unique([...$candidates[$value]['sites'], self::site($observation['url'])]));
                }
                if ($proof === self::VERIFIED) {
                    $candidates[$value]['named'] = array_values(array_unique([...$candidates[$value]['named'], self::site($observation['url'])]));
                    $candidates[$value]['maker'] = $candidates[$value]['maker'] || $isMaker;
                }
                $candidates[$value]['extract'] = $candidates[$value]['extract'] || $proof === self::EXTRACT;
            }

            $candidates = array_values($candidates);
            // The value comes last, so that the order in which pages were read decides nothing.
            usort($candidates, static fn (array $a, array $b): int => [$b['maker'], count($b['sites']), $a['value']] <=> [$a['maker'], count($a['sites']), $b['value']]);

            $policies = [];
            foreach ([self::PRIMARY_OR_TWO, self::TWO, self::THREE] as $policy) {
                $policies[$policy] = self::judge($field, $candidates, $policy);
            }

            $best = [self::BEST_SUPPORTED => $this->best($field, $candidates)];
            $best[self::CLEAR_SITES] = $this->clear($field, $candidates) ?? $best[self::BEST_SUPPORTED];
            foreach ($best as $policy => $taken) {
                $policies[$policy] = ['status' => $taken['status'], 'value' => $taken['value']];
            }
            if (! self::isPartProven($field, $candidates)) {
                $policies = array_map(self::offered(...), $policies);
                $best = array_map(static fn (array $taken): array => [...$taken, ...self::offered($taken)], $best);
            }
            foreach ($policies as $policy => $taken) {
                if ($taken['status'] === AttributeFinding::CONFIRMED && ($doubted = self::withDoubts($field, $candidates, (string) $taken['value'])) !== $candidates) {
                    $still = match ($policy) {
                        self::BEST_SUPPORTED => $this->best($field, $doubted),
                        self::CLEAR_SITES => $this->clear($field, $doubted) ?? $this->best($field, $doubted),
                        default => self::judge($field, $doubted, $policy),
                    };
                    if ($still['status'] !== AttributeFinding::CONFIRMED || $still['value'] !== $taken['value']) {
                        $policies[$policy] = self::offered($taken);
                        $best = isset($best[$policy]) ? [...$best, $policy => [...$best[$policy], ...$policies[$policy]]] : $best;
                    }
                }
            }
            $isTaken = isset($best[$rule]) && $best[$rule]['status'] === AttributeFinding::CONFIRMED;

            $findings[$field->code] = new AttributeFinding(
                $field->code, $policies[$rule]['status'], $policies[$rule]['status'] === AttributeFinding::CONFLICT ? null : $policies[$rule]['value'], $candidates, $unusable, $policies,
                $isTaken ? $best[$rule]['value'] : null, $isTaken ? $best[$rule]['level'] : EvidenceLevel::None,
            );
        }

        return $findings;
    }

    /**
     * @param  array{value: string, url: string, quote: string}  $observation
     * @param  array<string, string>  $pages
     * @param  array<string, string>  $extracts
     * @return array{proof: string, value: string}|null null when the field cannot keep the value
     */
    public function proofOf(AttributeField $field, array $observation, array $pages, array $extracts): ?array
    {
        $value = $this->matcher->match($field, $observation['value']);

        return $value === null ? null : ['proof' => $this->proof($field, $value, $observation, $pages, $extracts), 'value' => $value];
    }

    /**
     * Shops write the country of the brand where the country of production stands, all of them the same one. Only the manufacturer
     * proves it; what shops say is offered.
     *
     * @param  array<string, AttributeFinding>  $findings
     * @param  list<string>  $codes  fields about the place of production
     * @return array<string, AttributeFinding>
     */
    public function withOrigin(array $findings, array $codes): array
    {
        foreach (array_intersect_key($findings, array_flip($codes)) as $code => $finding) {
            $makers = array_column(array_filter($finding->candidates, static fn (array $candidate): bool => $candidate['maker']), 'value');
            $policies = array_map(static fn (array $taken): array => in_array((string) $taken['value'], array_map(strval(...), $makers), true) ? $taken : self::offered($taken), $finding->policies);
            $isOffered = $finding->isConfirmed() && ! in_array((string) ($finding->value ?? $finding->chosen), array_map(strval(...), $makers), true);
            $findings[$code] = new AttributeFinding($code, $isOffered ? AttributeFinding::SINGLE : $finding->status, $isOffered ? null : $finding->value, $finding->candidates, $finding->unusable, $policies, $finding->chosen ?? $finding->value, $finding->level);
        }

        return $findings;
    }

    /**
     * Adds the choice of the second model with its level, and what the compared rules would take of it.
     *
     * @param  list<AttributeField>  $fields
     * @param  array<string, AttributeFinding>  $findings
     * @param  array<string, string>  $chosen  code of the field => value; what the rule has taken already is not chosen again
     * @return array<string, AttributeFinding>
     */
    public function withChoice(array $fields, array $findings, array $chosen): array
    {
        foreach ($fields as $field) {
            $finding = $findings[$field->code];
            if ($finding->level !== EvidenceLevel::None) {
                continue;
            }
            // Different numbers about safety: not even an offer, the person reads the sources.
            $value = $field->safety && self::numbersDiffer($field, $finding->candidates) ? null : ($chosen[$field->code] ?? null);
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
            $own['sites'] !== [] && ! self::isPartProven($field, $candidates) => EvidenceLevel::OneSite,
            $own['maker'] && $against < 2 => EvidenceLevel::Manufacturer,
            ! $own['maker'] && count($own['sites']) >= 2 => EvidenceLevel::TwoSites,
            $against > 0 => EvidenceLevel::Disputed,
            $own['sites'] !== [] => EvidenceLevel::OneSite,
            default => EvidenceLevel::Extract,
        };
    }

    /**
     * One site alone is enough only with an answer that has proved right, and never for safety.
     * Otherwise its value is offered to a person.
     *
     * @param  list<AttributeField>  $fields
     * @param  array<string, AttributeFinding>  $findings
     * @param  array<string, array<string, float>>  $right  code of a field => answer => how often one site that gave it said the same as the others
     * @return array<string, AttributeFinding>
     */
    public function withSingleSites(array $fields, array $findings, array $right): array
    {
        foreach ($fields as $field) {
            $finding = $findings[$field->code];
            $isTrusted = ! $field->safety && ($right[$field->code][$finding->shown()] ?? 0.0) >= self::TRUSTED;
            if ($finding->level !== EvidenceLevel::OneSite || $finding->status !== AttributeFinding::CONFIRMED || $isTrusted) {
                continue;
            }
            $offered = ['status' => AttributeFinding::SINGLE, 'value' => $finding->value];
            $findings[$field->code] = new AttributeFinding(
                $finding->field, AttributeFinding::SINGLE, null, $finding->candidates, $finding->unusable,
                [...$finding->policies, self::BEST_SUPPORTED => $offered, self::CLEAR_SITES => $offered], $finding->value, $finding->level,
            );
        }

        return $findings;
    }

    /**
     * A feature nobody mentions is probably not there, when enough sites describe the product: the more often the sites of this
     * shop name the feature of products that have it, the fewer silent ones are enough. Silence proves nothing: «no» is offered.
     *
     * @param  array<string, float>  $mentioned  code of a field => share of the sites that name the feature when it is there
     * @param  array<string, AttributeFinding>  $findings
     * @param  list<AttributeField>  $fields
     * @return array<string, AttributeFinding>
     */
    public function withSilence(array $fields, array $findings, array $mentioned): array
    {
        $sites = [];
        foreach ($findings as $finding) {
            $sites += array_flip(array_merge([], ...array_column($finding->candidates, 'sites')));
        }
        foreach ($fields as $field) {
            $finding = $findings[$field->code];
            $no = $field->answer('no');
            // Words that only fail the check are no silence: somebody does speak of the feature.
            $isNamed = array_any($finding->candidates, static fn (array $candidate): bool => (string) $candidate['value'] !== $no);
            if ($no === null || $isNamed || $field->safety || $finding->status !== AttributeFinding::MISSING || (1 - ($mentioned[$field->code] ?? 0.0)) ** count($sites) >= self::UNLIKELY) {
                continue;
            }
            $findings[$field->code] = new AttributeFinding(
                $finding->field, AttributeFinding::SINGLE, null, $finding->candidates, $finding->unusable,
                [...$finding->policies, ...array_fill_keys([self::BEST_SUPPORTED, self::CLEAR_SITES], ['status' => AttributeFinding::SINGLE, 'value' => $no])], $no, EvidenceLevel::NotMentioned,
            );
        }

        return $findings;
    }

    /**
     * A fact about the brand comes from its card. Without one nothing is taken: shops repeat a wrong country for all products
     * of a brand. What they say is kept for the person who fills the card.
     *
     * @param  list<AttributeField>  $fields
     * @param  array<string, AttributeFinding>  $findings
     * @param  array<string, ?string>  $values  code of a field about the brand => value of the card
     * @return array<string, AttributeFinding>
     */
    public function withBrand(array $fields, array $findings, array $values): array
    {
        foreach (array_intersect_key(array_column($fields, null, 'code'), $values) as $code => $field) {
            $finding = $findings[$code];
            $value = $values[$code];
            $isStated = array_any($finding->candidates, static fn (array $candidate): bool => (string) $candidate['value'] === $value);
            $own = $value === null || $isStated ? [] : [['value' => $value, 'shown' => $field->options[$value] ?? $value, 'sites' => [], 'maker' => false, 'extract' => false, 'sources' => []]];
            $status = static fn (string $status): string => match (true) {
                $value !== null => AttributeFinding::CONFIRMED,
                $status === AttributeFinding::CONFIRMED => AttributeFinding::SINGLE,
                default => $status,
            };
            $policies = array_map(static fn (array $verdict): array => ['status' => $status($verdict['status']), 'value' => $value ?? $verdict['value']], $finding->policies);
            $findings[$code] = new AttributeFinding(
                $code, $status($finding->status), $value, [...$own, ...$finding->candidates], $finding->unusable, $policies,
                $value ?? $finding->chosen, $value === null ? EvidenceLevel::None : EvidenceLevel::BrandCard,
            );
        }

        return $findings;
    }

    /**
     * @param  list<array{value: string, sites: list<string>, maker: bool}>  $candidates
     * @return array{status: string, value: ?string, level: EvidenceLevel}|null when the numbers still differ or too few sites are left
     */
    private function clear(AttributeField $field, array $candidates): ?array
    {
        if ($field->safety || ! self::numbersDiffer($field, $candidates)) {
            return null;
        }
        $times = array_count_values(array_merge(...array_column($candidates, 'sites')));
        $left = array_values(array_filter(
            array_map(static fn (array $candidate): array => [...$candidate, 'sites' => array_values(array_filter($candidate['sites'], static fn (string $site): bool => $times[$site] === 1))], $candidates),
            static fn (array $candidate): bool => $candidate['sites'] !== [],
        ));
        $stated = self::together($field, $left);
        if (count($stated) !== 1 || count($stated[0]['sites']) < 2) {
            return null;
        }

        return ['status' => AttributeFinding::CONFIRMED, 'value' => (string) $stated[0]['value'], 'level' => EvidenceLevel::TwoSites];
    }

    /**
     * A size of a part needs the manufacturer or two sites that name the part. Every other proven number still counts as a contradiction.
     *
     * @param  list<array{named: list<string>, maker: bool}>  $candidates
     */
    private static function isPartProven(AttributeField $field, array $candidates): bool
    {
        return ($field->part === [] && ! MeasuredPart::isLimit($field)) || in_array(true, array_column($candidates, 'maker'), true)
            || count(array_unique(array_merge([], ...array_column($candidates, 'named')))) >= 2;
    }

    /**
     * Words that prove nothing may still speak against: what nobody has checked, and for a number or for safety also what the
     * second model refused. A value is taken only when it wins with these sites on the other side.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private static function withDoubts(AttributeField $field, array $candidates, string $taken): array
    {
        return array_map(static function (array $candidate) use ($field, $taken): array {
            if ((string) $candidate['value'] === $taken) {
                return $candidate;
            }
            $counts = $field->safety || is_numeric($candidate['shown']) ? [self::NOT_CHECKED, self::NOT_SAID] : [self::NOT_CHECKED];
            $doubts = array_filter($candidate['sources'], static fn (array $source): bool => in_array($source['proof'], $counts, true));
            $sites = array_map(static fn (array $source): string => self::site($source['url']), $doubts);

            return [...$candidate, 'sites' => array_values(array_unique([...$candidate['sites'], ...$sites])), 'maker' => $candidate['maker'] || in_array(true, array_column($doubts, 'maker'), true)];
        }, $candidates);
    }

    /**
     * @param  array{status: string, value: ?string}  $taken
     * @return array{status: string, value: ?string}
     */
    private static function offered(array $taken): array
    {
        return ['status' => $taken['status'] === AttributeFinding::CONFIRMED ? AttributeFinding::SINGLE : $taken['status'], 'value' => $taken['value']];
    }

    /**
     * What the sites together say. An option with more details also has the votes of the ones it contains: who writes «ISOFIX»
     * does not deny «ISOFIX and seat belt».
     *
     * @param  list<array{value: string, sites: list<string>, maker: bool}>  $candidates
     * @return array{status: string, value: ?string, level: EvidenceLevel} a value with the status of a dispute is only offered to a person
     */
    private function best(AttributeField $field, array $candidates): array
    {
        $stated = self::together($field, $candidates);
        if ($stated === []) {
            return ['status' => AttributeFinding::MISSING, 'value' => null, 'level' => EvidenceLevel::None];
        }
        $makers = array_values(array_filter($stated, static fn (array $candidate): bool => $candidate['maker']));
        $isNumbers = self::numbersDiffer($field, $candidates);
        $first = match (true) {
            $isNumbers && $field->safety => null,
            count($makers) === 1 => $makers[0],
            $makers !== [] => null,
            default => self::ahead($stated) ?? self::ahead($this->withDetails($field, $stated)),
        };
        if ($first === null) {
            return ['status' => AttributeFinding::CONFLICT, 'value' => null, 'level' => EvidenceLevel::None];
        }

        if ($isNumbers) {
            return ['status' => AttributeFinding::CONFLICT, 'value' => (string) $first['value'], 'level' => EvidenceLevel::None];
        }

        return ['status' => AttributeFinding::CONFIRMED, 'value' => (string) $first['value'], 'level' => match (true) {
            $first['maker'] => EvidenceLevel::Manufacturer,
            count($stated) > 1 => EvidenceLevel::MostSites,
            count($first['sites']) > 1 => EvidenceLevel::TwoSites,
            default => EvidenceLevel::OneSite,
        }];
    }

    /**
     * @param  list<array{value: string, sites: list<string>, maker: bool}>  $stated
     * @return array{value: string, sites: list<string>, maker: bool}|null what most sites state, null when they are divided
     */
    private static function ahead(array $stated): ?array
    {
        usort($stated, static fn (array $a, array $b): int => count($b['sites']) <=> count($a['sites']));

        $against = array_sum(array_map(static fn (array $other): int => count($other['sites']), array_slice($stated, 1)));

        return count($stated[0]['sites']) >= self::AHEAD * $against ? $stated[0] : null;
    }

    /**
     * @param  list<array{value: string, sites: list<string>, maker: bool}>  $stated
     * @return list<array{value: string, sites: list<string>, maker: bool}>
     */
    private function withDetails(AttributeField $field, array $stated): array
    {
        $isContained = [];
        foreach ($stated as $i => $candidate) {
            foreach ($stated as $j => $other) {
                // One shop alone does not make a detail of what all the others say.
                if (count($candidate['sites']) >= 2 && $this->matcher->details($field, (string) $candidate['value'], (string) $other['value'])) {
                    $stated[$i]['sites'] = array_values(array_unique([...$stated[$i]['sites'], ...$other['sites']]));
                    $isContained[$j] = true;
                }
            }
        }

        return array_values(array_diff_key($stated, $isContained));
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
     * give a value the page does not state at that place; none of that is evidence.
     *
     * @param  array{url: string, quote: string}  $observation
     * @param  array<string, string>  $pages
     * @param  array<string, string>  $extracts
     */
    private function proof(AttributeField $field, string $value, array $observation, array $pages, array $extracts): string
    {
        $isRead = isset($pages[$observation['url']]);
        $text = $pages[$observation['url']] ?? $extracts[$observation['url']] ?? '';

        return $text === '' ? 'page_not_read' : ($this->reader->objection($field, $value, $observation['quote'], $text) ?? match (true) {
            ! $isRead => self::EXTRACT,
            $this->reader->namesPart($field, $value, $observation['quote'], $text) => self::VERIFIED,
            default => self::UNNAMED,
        });
    }
}
