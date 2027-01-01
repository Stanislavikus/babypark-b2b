<?php

namespace App\Services\Ai\Attributes;

use App\Services\Ai\BuyerVoice\VoiceModel;

/** Everything collected about one product during one search: pages with their roles, extracts and statements. */
final class ResearchCase
{
    /** Letters of the page shown before and after a quote. */
    private const int AROUND = 120;

    /** @var array<string, WebPage> opened pages by address */
    public array $opened = [];

    /** @var array<string, string> address => extract of the search, also of pages that did not open */
    public array $extracts = [];

    /** @var array<string, array<string, true>> address => what the searches that found it were about */
    public array $foundBy = [];

    /** @var array<string, array{url: string, name: string, role: PageRole}> */
    public array $sorted = [];

    /** @var list<array{field: string, value: string, url: string, quote: string, laboratory: string, proof?: string, is_said?: bool}> */
    private array $stated = [];

    /** @var array<string, array<string, string>> address => code of a field the page was asked about => its settings then, see ProofRules::reading() */
    private array $asked = [];

    /** @var array<string, true> addresses given to the first reader */
    private array $read = [];

    /** The name of the model alone, once it was found in the name of the product. */
    private ?string $named = null;

    /** @var list<string> words that make another version of the model */
    private array $versions = [];

    /**
     * @param  list<AttributeField>  $fields
     * @param  array<string, FieldPassport>  $passports
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly AttributeSubject $subject,
        public readonly array $fields,
        public readonly array $passports,
    ) {}

    /**
     * What a page said in an earlier search. It is not paid for again, except for fields it was never asked about.
     *
     * @param  array{url: string, name: string, role: PageRole}  $page
     * @param  array<string, string>  $asked
     * @param  list<array<string, mixed>>  $stated
     */
    public function recall(string $model, array $page, array $asked, array $stated, ?WebPage $text): void
    {
        $url = $page['url'];
        $this->extracts[$url] ??= '';
        $this->foundBy[$url]['known'] = true;
        $this->asked[$url] = $asked;
        if ($text !== null) {
            $this->opened[$url] = $text;
        }
        $this->learn(['model' => $model, 'pages' => [$page]]);
        $this->add(array_map(static fn (array $said): array => [...$said, 'url' => $url], $stated));
    }

    /** @return array<string, array{name: string, role: PageRole, asked: array<string, string>, stated: list<array<string, mixed>>}> address => what the page says, to be kept */
    public function testimonies(): array
    {
        $pages = array_map(fn (array $page): array => ['name' => $page['name'], 'role' => $page['role'], 'asked' => $this->asked[$page['url']] ?? [], 'stated' => []], $this->sorted);
        foreach ($this->stated as $said) {
            if (isset($pages[$said['url']])) {
                $pages[$said['url']]['stated'][] = array_diff_key($said, ['url' => 0]);
            }
        }

        return $pages;
    }

    public function named(): string
    {
        return (string) $this->named;
    }

    /** @param array{model: string, pages: list<array{url: string, name: string, role: PageRole}>} $sorted */
    public function learn(array $sorted): void
    {
        $this->sorted += array_column($sorted['pages'], null, 'url');
        $this->named ??= VoiceModel::namesExactly($this->subject->name, $sorted['model']) ? $sorted['model'] : null;
        if ($this->named === null) {
            return;
        }

        // A page of another version shows which word makes the version. A word of the name of the wanted product is none.
        $words = array_map(
            fn (array $page): ?string => $page['role'] === PageRole::Version ? VoiceModel::wordBehind($page['name'], $this->named) : null,
            array_values($this->sorted),
        );
        $this->versions = array_values(array_diff(array_unique(array_filter($words)), [VoiceModel::wordBehind($this->subject->name, $this->named)]));
        $this->sorted = array_map(fn (array $page): array => $page['role']->isTheProduct() && in_array(VoiceModel::wordBehind($page['name'], $this->named), $this->versions, true)
            ? [...$page, 'role' => PageRole::Version]
            : $page, $this->sorted);
    }

    /**
     * Pages that may prove one of these fields and were not given to the first reader yet.
     *
     * @param  list<AttributeField>  $fields
     * @param  callable(array{url: string, role: PageRole}): bool  $isMaker  such pages are read first
     * @return array<string, list<AttributeField>> address => fields the page may prove
     */
    public function toRead(array $fields, int $ofProduct, int $ofOthers, callable $isMaker): array
    {
        $chosen = [];
        $pages = $this->sorted;
        uasort($pages, static fn (array $a, array $b): int => $isMaker($b) <=> $isMaker($a));
        foreach ($pages as $url => $page) {
            $provable = array_values(array_filter($fields, fn (AttributeField $field): bool => $page['role']->proves($this->passports[$field->code]->evidence) && ! isset($this->asked[$url][$field->code])));
            if ($provable === [] || isset($this->read[$url]) || ! isset($this->opened[$url])) {
                continue;
            }
            $left = $page['role']->isTheProduct() ? $ofProduct-- : $ofOthers--;
            if ($left > 0) {
                $chosen[$url] = $provable;
                $this->read[$url] = true;
                $this->asked[$url] = [...$this->asked[$url] ?? [], ...array_map(ProofRules::reading(...), array_column($provable, null, 'code'))];
            }
        }

        return $chosen;
    }

    /** @return array<string, WebPage> pages of the product itself */
    public function pagesOfTheProduct(): array
    {
        return array_filter($this->opened, fn (string $url): bool => isset($this->read[$url]) && $this->sorted[$url]['role']->isTheProduct(), ARRAY_FILTER_USE_KEY);
    }

    /** @param list<array{field: string, value: string, url: string, quote: string, laboratory: string, proof?: string, is_said?: bool}> $stated */
    public function add(array $stated): void
    {
        $key = static fn (array $said): string => json_encode([$said['url'], $said['field'], $said['value'], $said['quote'], $said['laboratory']], JSON_THROW_ON_ERROR);
        $known = array_flip(array_map($key, $this->stated));
        foreach ($stated as $said) {
            if (! isset($known[$key($said)])) {
                $known[$key($said)] = true;
                $this->stated[] = $said;
            }
        }
    }

    /**
     * Remembers for every new statement whether its quote stands on the page and whether its words say the answer.
     *
     * @param  callable(AttributeField, array<string, mixed>): ?array{proof: string, value: string}  $proof  of one statement, null when the field cannot keep its value
     * @param  callable(list<array<string, mixed>>): list<bool|null>  $check  of quotes that do not name the answer themselves
     */
    public function weigh(callable $proof, callable $check): void
    {
        $fields = array_column($this->fields, null, 'code');
        $open = [];
        foreach ($this->stated as $i => $said) {
            $field = $fields[$said['field']] ?? null;
            if ($field === null || isset($said['is_said'])) {
                continue;
            }
            $found = $said['proof'] ?? null;
            if ($found === null && ($seen = $proof($field, $said)) !== null) {
                $found = $seen['proof'];
                $this->stated[$i] = [...$said, 'proof' => $found, 'checked' => ProofRules::checking($field), ...($field->options === [] ? [] : ['option' => $seen['value']])];
            }
            if (! in_array($found, [AttributeConsensus::VERIFIED, AttributeConsensus::UNNAMED], true)) {
                continue;
            }
            if (QuoteCheck::isPlain($field, $said['value'], $said['quote'])) {
                $this->stated[$i]['is_said'] = true;
            } else {
                // Shops copy texts from each other: the same words are looked at once.
                $open[json_encode([$said['field'], mb_strtolower($said['value']), ValueMatcher::words($said['quote'])], JSON_THROW_ON_ERROR)][] = $i;
            }
        }
        if ($open === []) {
            return;
        }
        $answers = $check(array_map(fn (array $same): array => [
            'field' => $fields[$this->stated[$same[0]]['field']], 'meaning' => $this->passports[$this->stated[$same[0]]['field']]->meaning,
            'value' => $this->stated[$same[0]]['value'], 'quote' => $this->stated[$same[0]]['quote'],
            'around' => $this->around($this->stated[$same[0]]),
        ], array_values($open)));
        foreach (array_values($open) as $number => $same) {
            foreach ($answers[$number] === null ? [] : $same as $i) {
                $this->stated[$i]['is_said'] = $answers[$number];
            }
        }
    }

    /** @param array{url: string, quote: string} $said */
    private function around(array $said): string
    {
        $text = ($this->opened[$said['url']] ?? null)?->full() ?? '';
        $place = mb_stripos($text, mb_substr($said['quote'], 0, 40));

        return $place === false ? '' : mb_substr($text, max(0, $place - self::AROUND), mb_strlen($said['quote']) + 2 * self::AROUND);
    }

    /** @return list<array{field: string, value: string, url: string, quote: string, laboratory: string, proof?: string, is_said: bool|null}> only what counts */
    public function observations(): array
    {
        $labels = array_column($this->fields, 'label', 'code');
        $fields = array_column($this->fields, null, 'code');

        // What nobody has checked yet proves something only when the words name the answer themselves.
        return array_map(static fn (array $said): array => [...$said, 'is_said' => $said['is_said'] ?? (QuoteCheck::isPlain($fields[$said['field']], $said['value'], $said['quote']) ? true : null)], array_values(array_filter($this->stated, function (array $observation) use ($labels): bool {
            $evidence = $this->passports[$observation['field']]->evidence ?? null;
            if ($evidence === null) {
                return false;
            }
            // The extract of a page nobody opened: what the page is about is unknown, so its words must name the model.
            $role = $this->sorted[$observation['url']]['role'] ?? null;
            $proves = $role?->proves($evidence) ?? VoiceModel::namesExactly($this->extracts[$observation['url']] ?? '', (string) $this->named, $this->versions);

            return $proves
                // The result of one laboratory is not the result of another, on whatever page it stands.
                && ($evidence !== AttributeEvidence::Test || VoiceModel::namesExactly($labels[$observation['field']] ?? '', $observation['laboratory']))
                && (! $role?->mustNameTheModel() || ($this->named !== null && VoiceModel::namesExactly($observation['quote'], $this->named, $this->versions)));
        })));
    }

    /** @return array<string, string> address => text */
    public function texts(): array
    {
        return array_map(static fn (WebPage $page): string => $page->full(), $this->opened);
    }

    /** @return array<string, string> extracts of pages that did not open and that name the model */
    public function closedExtracts(): array
    {
        return array_filter($this->extracts, fn (string $extract, string $url): bool => ! isset($this->opened[$url])
            && VoiceModel::namesExactly($extract, (string) $this->named, $this->versions), ARRAY_FILTER_USE_BOTH);
    }

    /** @return list<array{url: string, name: string, role: PageRole, read: bool, found_by: list<string>}> */
    public function pages(): array
    {
        return array_values(array_map(fn (array $page): array => [...$page, 'read' => isset($this->read[$page['url']]), 'found_by' => array_keys($this->foundBy[$page['url']] ?? [])], $this->sorted));
    }
}
