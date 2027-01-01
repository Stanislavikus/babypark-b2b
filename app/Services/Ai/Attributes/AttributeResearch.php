<?php

namespace App\Services\Ai\Attributes;

use App\Models\AiModel;
use App\Models\ConnectorAccount;
use App\Models\Workspace;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiCost;
use App\Services\Ai\BuyerVoice\VoiceMarket;
use App\Services\Ai\DataEndpoint;
use App\Services\Ai\Keywords\KeywordSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\Brands\BrandSourceRegistry;

/**
 * Finds the characteristics of one product on the internet. Code searches, opens the pages and checks every quote; a cheap
 * model sorts and reads them, and a second model says what the found evidence proves. Works for any trade: the product, the
 * fields and their lists are data. Changes no product.
 */
final class AttributeResearch
{
    public const string TASK = 'attribute_research';

    /** The first results of one search that are opened, in the first and in the second round. */
    private const array RESULTS = [1 => 10, 2 => 6];

    /** Pages of one site from one search: more of them repeat each other in other colours. */
    private const int OF_ONE_SITE = 2;

    /** Pages of the product and pages of other things (adapters, tests) one round reads. */
    private const array READ = [1 => [8, 6], 2 => [14, 6]];

    /** Characteristics named in one search, and searches with them, in the second round. */
    private const int FIELDS_IN_QUERY = 3;

    private const int QUERIES = 3;

    private const int OTHER_SIDES = 6;

    private const int BRAND_SITES = 2;

    /** Searches of the second round in other countries: the barcode in two of them, the name in one. */
    private const int ABROAD = 3;

    /** Searches of the first round: the name, the table of characteristics, the barcode and the article. */
    private const int FIRST_QUERIES = 4;

    /** How shops of a language head the table of characteristics. */
    private const array TABLE = [
        'uk' => 'характеристики', 'pl' => 'dane techniczne', 'de' => 'technische daten', 'it' => 'caratteristiche', 'fr' => 'caractéristiques',
        'es' => 'características', 'nl' => 'specificaties', 'cs' => 'parametry', 'sk' => 'parametre', 'ro' => 'specificații', 'hu' => 'műszaki adatok',
        'sv' => 'specifikationer', 'da' => 'specifikationer', 'pt' => 'características',
    ];

    public function __construct(
        private readonly ResearchMemory $memory,
        private readonly FieldPassports $passports,
        private readonly PageSorter $sorter,
        private readonly PageReading $reading,
        private readonly AttributeJudge $judge,
        private readonly AttributeConsensus $consensus,
        private readonly BrandSourceRegistry $brandSites,
        private readonly FeatureMemory $features,
        private readonly BrandFacts $brandFacts,
        private readonly PageTestimonies $testimonies,
        private readonly QuoteCheck $quotes,
    ) {}

    /** More than the search of one product can cost: every page at its largest size, and every answer. Shown before anything is paid. */
    public static function highestCost(AiModel $reader, AiModel $judge, int $fields): string
    {
        $page = 14_000 + $fields * 120;
        $pages = array_sum(array_merge(...self::READ));
        $further = self::ABROAD + self::QUERIES + 2 + self::BRAND_SITES + self::OTHER_SIDES;
        $opened = self::FIRST_QUERIES * self::RESULTS[1] + $further * self::RESULTS[2];

        return array_reduce([
            bcmul(DataEndpoint::WebSearch->cost(1), (string) (self::FIRST_QUERIES + $further), 6),
            AiCost::of($reader, 12_000, 8_000 * (int) ceil($fields / 25)),
            bcmul(AiCost::of($reader, 25_000, 4_000), (string) (int) ceil($opened / 14 + 1), 6),
            bcmul(AiCost::of($reader, $page, 6_000), (string) $pages, 6),
            bcmul(AiCost::of($judge, 45_000, 14_000), '6', 6),
            AiCost::of($judge, 45_000, 4_000),
            bcmul(AiCost::of($judge, 45_000, 6_000), (string) (4 * intdiv(QuoteCheck::MOST, QuoteCheck::PORTION)), 6),
            AiCost::of($reader, 45_000, 6_000),
        ], static fn (string $sum, string $cost): string => bcadd($sum, $cost, 6), '0');
    }

    /**
     * @param  list<AttributeField>  $fields
     * @param  AiModel  $reader  sorts and reads the pages
     * @param  AiModel  $judge  reads them once more and decides; of another provider, so that it does not repeat the same mistakes
     */
    public function run(Workspace $workspace, AttributeSubject $subject, array $fields, AiModel $reader, AiModel $judge): AttributeReport
    {
        $country = (string) ProcessVersions::of(KeywordSettings::class)->settings($workspace)['country'];
        $language = VoiceMarket::isKnown($country) ? VoiceMarket::language($country) : 'en';
        $before = $this->memory->spentUsd();
        $case = new ResearchCase((string) $workspace->id, $subject, $fields, array_map(static fn (): FieldPassport => new FieldPassport, array_column($fields, null, 'code')));
        $stopped = null;
        $chosen = $rounds = $ofTheShop = [];

        try {
            $passports = $this->passports->of($workspace, $fields, $reader, $language);
            $ofTheShop = array_keys(array_filter($passports, static fn (FieldPassport $passport): bool => $passport->evidence === AttributeEvidence::Shop));
            $fields = array_values(array_filter($fields, static fn (AttributeField $field): bool => ! in_array($field->code, $ofTheShop, true)));
            $case = new ResearchCase((string) $workspace->id, $subject, $fields, $passports);
            $this->testimonies->recall($workspace, $case);
            $this->weigh($workspace, $case, $judge);

            foreach ([1, 2] as $round) {
                $open = $round === 1 ? $fields : $this->unproven($case);
                if ($open === []) {
                    break;
                }
                $queries = $round === 1
                    ? self::firstQueries($subject, $country, $language)
                    : self::furtherQueries($subject, $open, $passports, $country, $language, $this->brandSites->sites((string) $workspace->id, $subject->brandId, $subject->categoryId));
                $this->collect($workspace, $case, $open, $reader, $queries, $round);
                $this->weigh($workspace, $case, $judge);
                $rounds[] = ['round' => $round, 'searches' => count($queries), 'pages_opened' => count($case->opened), 'answered' => count($fields) - count($this->unanswered($case))];
            }

            $case->add($this->reading->together($workspace, $subject, $fields, $passports, $case->pagesOfTheProduct(), $judge));
            $this->weigh($workspace, $case, $judge);
            $open = $this->unanswered($case);
            if ($open !== []) {
                $case->add($this->reading->extracts($workspace, $subject, $open, $passports, $case->closedExtracts(), $reader));
            }

            $findings = $this->decide($case);
            $chosen = self::sure($fields, $findings, $this->consensus);
            $chosen += $this->judge->choose(
                $workspace, $subject, array_values(array_filter($fields, static fn (AttributeField $field): bool => ! isset($chosen[$field->code]))),
                $passports, $findings, $case->texts() + $case->extracts, $judge,
            );
        } catch (AiCallFailed $failure) {
            // What was found before is kept: a refused or failed request ends the search, it does not erase it.
            $stopped = $failure->reason->value;
        }
        $this->testimonies->keep($workspace, $case);

        $findings = $this->consensus->withChoice($case->fields, $this->decide($case), $chosen);
        if (self::rule() !== AttributeConsensus::PRIMARY_OR_TWO) {
            $findings = $this->consensus->withSingleSites($case->fields, $findings, $this->features->single($case->workspaceId));
            // A search that was stopped has not read enough to say that nobody mentions something.
            if ($stopped === null) {
                $findings = $this->consensus->withSilence($case->fields, $findings, $this->features->of($case->workspaceId));
            }
        }
        $findings = $this->consensus->withOrigin($findings, array_keys(array_filter($case->passports, static fn (FieldPassport $passport): bool => $passport->evidence === AttributeEvidence::Origin)));
        $findings = $this->consensus->withBrand($case->fields, $findings, $this->brandFacts->of($case->workspaceId, $subject->brandId, $case->fields));

        return new AttributeReport(
            $subject, $reader->model_id.' + '.$judge->model_id, $findings,
            $case->pages(), $rounds, bcsub($this->memory->spentUsd(), $before, 6), $stopped, $ofTheShop,
            array_map(ProofRules::of(...), array_column($fields, null, 'code')),
        );
    }

    /**
     * Searches, opens, sorts and reads.
     *
     * @param  list<AttributeField>  $fields  what is looked for
     * @param  list<array{string, string, string, string}>  $queries  words, country, language, what the search is about
     *
     * @throws AiCallFailed
     */
    private function collect(Workspace $workspace, ResearchCase $case, array $fields, AiModel $reader, array $queries, int $round): void
    {
        $new = [];
        // The shop's own site repeats what the shop wrote itself: it proves nothing.
        $own = ConnectorAccount::query()->where('workspace_id', $workspace->id)->pluck('base_url')->filter()->map(AttributeConsensus::site(...))->all();
        foreach ($queries as [$query, $country, $language, $about]) {
            $found = array_filter($this->memory->search($workspace, $query, $country, $language), static fn (array $result): bool => ! in_array(AttributeConsensus::site($result['url']), $own, true));
            $sites = [];
            foreach (array_slice($found, 0, self::RESULTS[$round]) as $result) {
                $site = AttributeConsensus::site($result['url']);
                $sites[$site] = ($sites[$site] ?? 0) + 1;
                if ($sites[$site] > self::OF_ONE_SITE) {
                    continue;
                }
                $case->foundBy[$result['url']][$about] = true;
                if (! isset($case->extracts[$result['url']])) {
                    $case->extracts[$result['url']] = $result['text'];
                    $page = $this->memory->page($workspace, $result['url']);
                    if ($page !== null) {
                        $new[$result['url']] = $case->opened[$result['url']] = $page;
                    }
                }
            }
        }
        if ($new !== []) {
            $case->learn($this->sorter->sort($workspace, $case->subject, $new, $reader));
        }
        foreach ($case->toRead($fields, self::READ[$round][0], self::READ[$round][1], fn (array $page): bool => $page['role']->isTheProduct() && $this->isConfirmed($page['url'], $case)) as $url => $provable) {
            $case->add($this->reading->one($workspace, $case->subject, $provable, $case->passports, $url, $case->opened[$url], $case->sorted[$url]['role'], $reader));
        }
    }

    /**
     * Checks what was read since the last time, and keeps it at once: it is paid for, whatever happens next.
     *
     * @throws AiCallFailed
     */
    private function weigh(Workspace $workspace, ResearchCase $case, AiModel $judge): void
    {
        $texts = $case->texts();
        try {
            $case->weigh(
                fn (AttributeField $field, array $said): ?array => $this->consensus->proofOf($field, $said, $texts, $case->extracts),
                fn (array $items): array => $this->quotes->check($workspace, $case->subject, $items, $judge),
            );
        } finally {
            $this->testimonies->keep($workspace, $case);
        }
    }

    /**
     * The name as the shop writes it, the table of characteristics, and the two codes that belong to this product alone. A
     * barcode a shop printed for itself is not searched: elsewhere it is another thing.
     *
     * @return list<array{string, string, string, string}>
     */
    private static function firstQueries(AttributeSubject $subject, string $country, string $language): array
    {
        $queries = [
            [$subject->name, $country, $language, 'name'],
            [$subject->searchName().' '.(self::TABLE[$language] ?? 'specifications'), $country, $language, 'name'],
        ];
        if (($barcode = $subject->publicBarcode()) !== null) {
            $queries[] = [$barcode, $country, $language, 'barcode'];
        }
        if (filled($subject->code)) {
            $queries[] = [trim($subject->brand.' '.$subject->code), $country, $language, 'code'];
        }

        return $queries;
    }

    /**
     * The same product in other countries: where its barcode was registered and in English. Shops and catalogues there keep full
     * tables that no shop of the home country has.
     *
     * @return list<array{string, string, string, string}>
     */
    private static function abroad(AttributeSubject $subject, string $country): array
    {
        $barcode = $subject->publicBarcode();
        $registered = VoiceMarket::ofBarcode($barcode);
        $queries = [];
        if ($barcode !== null) {
            foreach (array_unique(array_filter([$registered, 'GB'])) as $market) {
                $queries[] = [$barcode, $market, VoiceMarket::language($market), 'barcode'];
            }
        }
        if ($registered !== null && VoiceMarket::language($registered) !== 'en') {
            $language = VoiceMarket::language($registered);
            $queries[] = [$subject->searchName().' '.self::TABLE[$language], $registered, $language, 'name'];
        }

        return array_values(array_filter($queries, static fn (array $query): bool => $query[1] !== $country));
    }

    /**
     * Searches for what is not proven yet: the product abroad, then the names of the fields in the language of the shop, in English,
     * for the manual, on the confirmed sites of the brand, and for the page of the other side.
     *
     * @param  list<AttributeField>  $open
     * @param  array<string, FieldPassport>  $passports
     * @param  list<string>  $sites
     * @return list<array{string, string, string, string}>
     */
    private static function furtherQueries(AttributeSubject $subject, array $open, array $passports, string $country, string $language, array $sites): array
    {
        $name = $subject->searchName();
        $words = static fn (array $fields, string $which): string => implode(' ', array_filter(array_map(
            static fn (AttributeField $field): string => trim(preg_split('/[;,]/', $passports[$field->code]->{$which})[0]), $fields,
        )));
        $queries = self::abroad($subject, $country);
        foreach (array_slice(array_chunk($open, self::FIELDS_IN_QUERY), 0, self::QUERIES) as $portion) {
            $queries[] = [$name.' '.$words($portion, 'words'), $country, $language, 'missing'];
        }
        $queries[] = [$name.' specifications '.$words(array_slice($open, 0, self::FIELDS_IN_QUERY), 'english'), 'GB', 'en', 'missing'];
        $queries[] = [$name.' technical data manual', 'DE', 'en', 'manual'];
        foreach (array_slice($sites, 0, self::BRAND_SITES) as $site) {
            $queries[] = ["site:{$site} {$name}", 'US', 'en', 'brand_site'];
        }
        $sides = array_unique(array_filter(array_map(static fn (AttributeField $field): string => trim($passports[$field->code]->where), $open)));
        foreach (array_slice($sides, 0, self::OTHER_SIDES) as $where) {
            $queries[] = [$name.' '.$where, 'GB', 'en', 'other_side'];
        }

        return $queries;
    }

    /** @return array<string, AttributeFinding> */
    private function decide(ResearchCase $case): array
    {
        $confirmed = array_filter($case->sorted, fn (array $page): bool => $this->isConfirmed($page['url'], $case));
        // Its other pages speak for the manufacturer only when one of them is about the product itself.
        $sites = array_map(AttributeConsensus::site(...), array_column(array_filter($confirmed, static fn (array $page): bool => $page['role']->isTheProduct()), 'url'));
        $makers = array_filter(array_column($confirmed, 'url'), static fn (string $url): bool => in_array(AttributeConsensus::site($url), $sites, true));

        return $this->consensus->decide($case->fields, $case->observations(), $case->texts(), array_values($makers), $case->extracts, self::rule());
    }

    /** What is taken without a person. The other rules are only counted beside it. */
    private static function rule(): string
    {
        return ProofRules::rule();
    }

    /** Whether a person confirmed the address as one of the brand for this category; an address that looks like the brand is not enough. */
    private function isConfirmed(string $url, ResearchCase $case): bool
    {
        return $this->brandSites->confirms($case->workspaceId, $case->subject->brandId, $url, $case->subject->categoryId);
    }

    /**
     * What a second search can still settle: first the fields nobody states, then values of one site, then options on which the sites
     * are divided. What was found is not told to the search, and the rule of proof stays the same. Different numbers stay a question
     * however many pages are read (ADR-124), so nothing is paid for them.
     *
     * @return list<AttributeField>
     */
    private function unproven(ResearchCase $case): array
    {
        $findings = $this->decide($case);
        $with = static fn (string $status): array => array_filter($case->fields, static fn (AttributeField $field): bool => $findings[$field->code]->status === $status);

        return [
            ...$with(AttributeFinding::MISSING),
            ...$with(AttributeFinding::SINGLE),
            ...array_filter($with(AttributeFinding::CONFLICT), static fn (AttributeField $field): bool => $field->options !== []),
        ];
    }

    /** @return list<AttributeField> fields nobody states */
    private function unanswered(ResearchCase $case): array
    {
        $findings = $this->decide($case);

        return array_values(array_filter($case->fields, static fn (AttributeField $field): bool => $findings[$field->code]->status === AttributeFinding::MISSING));
    }

    /**
     * What needs no second look: two sites or more state it, or the manufacturer states the number, and nobody contradicts.
     * Zero always needs one: shops leave it in empty columns.
     *
     * @param  list<AttributeField>  $fields
     * @param  array<string, AttributeFinding>  $findings
     * @return array<string, string>
     */
    private static function sure(array $fields, array $findings, AttributeConsensus $consensus): array
    {
        $sure = [];
        foreach ($fields as $field) {
            $best = $findings[$field->code]->candidates[0] ?? null;
            if ($best !== null && ! ($field->isNumber() && (float) $best['value'] === 0.0)
                && (count($best['sites']) >= 2 || ($best['maker'] && $field->isNumber()))
                && ! $consensus->isDisputed($field, $findings[$field->code]->candidates, $best['value'])) {
                $sure[$field->code] = $best['value'];
            }
        }

        return $sure;
    }
}
