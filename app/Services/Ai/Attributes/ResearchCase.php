<?php

namespace App\Services\Ai\Attributes;

use App\Services\Ai\BuyerVoice\VoiceModel;

/** Everything collected about one product during one search: pages with their roles, extracts and statements. */
final class ResearchCase
{
    /** @var array<string, WebPage> opened pages by address */
    public array $opened = [];

    /** @var array<string, string> address => extract of the search, also of pages that did not open */
    public array $extracts = [];

    /** @var array<string, array<string, true>> address => what the searches that found it were about */
    public array $foundBy = [];

    /** @var array<string, array{url: string, name: string, role: PageRole}> */
    public array $sorted = [];

    /** @var list<array{field: string, value: string, url: string, quote: string, laboratory: string}> */
    private array $stated = [];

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
            $provable = array_values(array_filter($fields, fn (AttributeField $field): bool => $page['role']->proves($this->passports[$field->code]->evidence)));
            if ($provable === [] || isset($this->read[$url])) {
                continue;
            }
            $left = $page['role']->isTheProduct() ? $ofProduct-- : $ofOthers--;
            if ($left > 0) {
                $chosen[$url] = $provable;
                $this->read[$url] = true;
            }
        }

        return $chosen;
    }

    /** @return array<string, WebPage> pages of the product itself */
    public function pagesOfTheProduct(): array
    {
        return array_filter($this->opened, fn (string $url): bool => isset($this->read[$url]) && $this->sorted[$url]['role']->isTheProduct(), ARRAY_FILTER_USE_KEY);
    }

    /** @param list<array{field: string, value: string, url: string, quote: string, laboratory: string}> $stated */
    public function add(array $stated): void
    {
        array_push($this->stated, ...$stated);
    }

    /** @return list<array{field: string, value: string, url: string, quote: string, laboratory: string}> only what counts */
    public function observations(): array
    {
        $labels = array_column($this->fields, 'label', 'code');

        return array_values(array_filter($this->stated, function (array $observation) use ($labels): bool {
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
        }));
    }

    /** @return array<string, string> address => text */
    public function texts(): array
    {
        return array_map(static fn (WebPage $page): string => $page->full(), $this->opened);
    }

    /** @return array<string, string> address => text of the opened pages about the product itself, also of those no model has read */
    public function textsOfTheProduct(): array
    {
        return array_filter($this->texts(), fn (string $url): bool => ($this->sorted[$url]['role'] ?? null)?->isTheProduct() ?? false, ARRAY_FILTER_USE_KEY);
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
