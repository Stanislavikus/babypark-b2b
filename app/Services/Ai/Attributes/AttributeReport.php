<?php

namespace App\Services\Ai\Attributes;

/** The result of one search for the characteristics of one product. Nothing is written anywhere. */
final readonly class AttributeReport
{
    /**
     * @param  array<string, AttributeFinding>  $findings  by the code of the field
     * @param  list<array{url: string, name: string, role: PageRole, read: bool, found_by: list<string>}>  $pages  every page the model judged
     * @param  list<array{round: int, searches: int, pages_opened: int, answered: int}>  $rounds  how far each round got
     * @param  list<string>  $ofTheShop  fields only the shop itself can fill, like the time of delivery: no page is asked about them
     * @param  array<string, string>  $provenBy  code of the field => the rules the findings were decided by, see ProofRules
     */
    public function __construct(
        public AttributeSubject $subject,
        public string $model,
        public array $findings,
        public array $pages,
        public array $rounds,
        public string $costUsd,
        public ?string $stopped = null,
        public array $ofTheShop = [],
        public array $provenBy = [],
    ) {}

    /** @return array<string, int> status => number of fields */
    public function counts(): array
    {
        return array_count_values(array_map(static fn (AttributeFinding $finding): string => $finding->status, $this->findings));
    }

    /** @return array<string, int> level of proof => number of fields */
    public function levels(): array
    {
        return array_count_values(array_map(static fn (AttributeFinding $finding): string => $finding->level->value, $this->findings));
    }

    /**
     * How many fields each rule of confirmation would confirm on what this search collected, without a new search.
     *
     * @return array<string, int> rule => confirmed fields
     */
    public function confirmedByPolicy(): array
    {
        $confirmed = [];
        foreach ($this->findings as $finding) {
            foreach ($finding->policies as $policy => $verdict) {
                $confirmed[$policy] = ($confirmed[$policy] ?? 0) + (int) ($verdict['status'] === AttributeFinding::CONFIRMED);
            }
        }

        return $confirmed;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'product' => $this->subject->toPrompt(),
            'model' => $this->model,
            'cost_usd' => $this->costUsd,
            'stopped' => $this->stopped,
            'counts' => $this->counts(),
            'levels' => $this->levels(),
            'confirmed_by_policy' => $this->confirmedByPolicy(),
            'rounds' => $this->rounds,
            'pages' => $this->pages,
            'fields' => array_map(static fn (AttributeFinding $finding): array => (array) $finding, array_values($this->findings)),
        ];
    }
}
