<?php

namespace App\Services\Catalog\VariantGroups;

use App\Enums\VariantGroupProblem as Problem;
use App\Enums\VariantGroupRole as Role;
use App\Enums\VariantGroupTrust;

/**
 * Finds products that are variants of one product. The word of the source comes first, then the rule of the shop. Similar
 * names never make a group by themselves: names that only begin alike become a question for a person.
 */
final class GroupFinder
{
    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, GroupField>  $fields  by code
     */
    public function __construct(private readonly array $settings, private readonly array $fields) {}

    /**
     * @param  list<GroupItem>  $items
     * @param  list<string>  $declined  fingerprints of questions a person has already answered with "no"
     */
    public function find(array $items, array $declined = []): GroupResult
    {
        $bySource = [];
        $taken = [];
        // Records of the source are more exact than a code in a field of the card.
        foreach ([static fn (GroupItem $item): ?string => $item->sourceGroup, static fn (GroupItem $item): ?string => $item->sourceCode?->key] as $sourceKey) {
            $groups = [];
            foreach ($items as $item) {
                if (! isset($taken[$item->id]) && $sourceKey($item) !== null) {
                    $groups[$sourceKey($item)][] = $item;
                }
            }
            $groups = array_values(array_filter($groups, static fn (array $group): bool => count($group) > 1));
            array_push($bySource, ...$groups);
            $taken += array_flip(array_column(array_merge(...$groups), 'id'));
        }

        $byRule = [];
        $incomplete = [];
        foreach ($items as $item) {
            if (isset($taken[$item->id])) {
                continue;
            }
            $missing = $this->missing($item);
            if ($missing === []) {
                $byRule[$this->key($item)][] = $item;
            } else {
                $incomplete[] = ['item' => $item, 'missing' => $missing];
            }
        }
        $byRule = array_values(array_filter($byRule, static fn (array $group): bool => count($group) > 1));
        $questions = [];
        $asked = [];
        $rest = array_filter($items, static fn (GroupItem $item): bool => ! isset($taken[$item->id]));
        foreach ((new SameBeginnings($this->settings))->find(array_values($rest), $byRule) as ['beginning' => $beginning, 'items' => $group, 'rule' => $rule]) {
            $question = $this->proposal($group, false, $beginning);
            $questions[] = $question;
            // A declined question gives its exact part back.
            if (! in_array($question->fingerprint, $declined, true)) {
                $asked += $rule === null ? [] : [$rule => true];
            }
        }

        return new GroupResult([
            ...array_map(fn (array $group): GroupProposal => $this->proposal($group, true), $bySource),
            ...array_map(fn (array $group): GroupProposal => $this->proposal($group, false), array_values(array_diff_key($byRule, $asked))),
            ...$questions,
        ], $incomplete);
    }

    /** @return list<string> characteristics of the rule the product has no value for */
    private function missing(GroupItem $item): array
    {
        $match = GroupSettings::codes($this->roles($item), Role::Match);
        $missing = array_filter($match, static fn (string $code): bool => $code !== 'words' && ! isset($item->values[$code]));
        // Words tell a model only when nothing else does; then a product without them cannot be told from any other.
        if (array_diff($match, ['type', 'brand', 'words']) === [] && in_array('words', $match, true) && ! isset($item->values['words'])) {
            $missing[] = 'words';
        }

        return $match === [] ? ['type'] : array_values($missing);
    }

    private function key(GroupItem $item): string
    {
        $match = GroupSettings::codes($this->roles($item), Role::Match);
        $own = isset($this->settings['type_roles'][$item->typeId ?? '']) ? $item->typeId : '';

        return json_encode([$own, array_map(static fn (string $code): array => [$code, $item->values[$code]->key ?? ''], $match)], JSON_THROW_ON_ERROR);
    }

    /** @return list<array{code: string, role: string}> */
    private function roles(GroupItem $item): array
    {
        return GroupSettings::rolesFor($this->settings, $item->typeId);
    }

    /** @param non-empty-list<GroupItem> $items */
    private function proposal(array $items, bool $fromSource, ?string $beginning = null): GroupProposal
    {
        // A common product that already exists comes first: the others are added to it.
        usort($items, static fn (GroupItem $a, GroupItem $b): int => [$b->isGroup(), $a->id] <=> [$a->isGroup(), $b->id]);
        $roles = $this->roles($items[0]);
        $match = GroupSettings::codes($roles, Role::Match);
        $units = array_merge(...array_column($items, 'units'));
        // Choices of an existing product are declared once and do not follow the assortment.
        $axes = $items[0]->axes ?: array_values(array_filter(
            GroupSettings::codes($roles, Role::Choose),
            static fn (string $code): bool => array_any($units, static fn (GroupUnit $unit): bool => isset($unit->values[$code])),
        ));

        $common = [];
        $problems = [];
        $report = static function (Problem $problem, string $code = '', string $detail = '') use (&$problems): void {
            $problems[$problem->value.$code] ??= ['problem' => $problem, 'code' => $code, 'detail' => $detail];
        };
        if ($beginning !== null) {
            $common['model'] = GroupValue::of($beginning, VariantGroupTrust::Name);
            $report(Problem::SameBeginning, '', $beginning);
        }
        foreach ($beginning === null ? $match : array_diff($match, ['model', 'words']) as $code) {
            $values = array_map(static fn (GroupItem $item): ?GroupValue => $item->values[$code] ?? null, $items);
            if (count(array_unique(array_map(static fn (?GroupValue $value): string => $value->key ?? '', $values))) > 1) {
                $report(Problem::SourceDiffers, $code, self::texts($values));
            } elseif ($values[0] !== null) {
                $common[$code] = array_find($values, static fn (?GroupValue $value): bool => $value?->other !== null) ?? $values[0];
            }
            $this->reportOrigin($code, $values, $report);
        }
        $this->reportSourceCodes($items, $report);
        $this->reportChoices($axes, $units, $report);
        $this->reportCards($items, $report);
        $this->reportRest($items, $roles, $axes, $report);
        if (count(array_filter($items, static fn (GroupItem $item): bool => $item->isGroup())) > 1) {
            $report(Problem::SeveralGroups);
        }
        usort($problems, static fn (array $a, array $b): int => $b['problem']->needsDecision() <=> $a['problem']->needsDecision());

        return new GroupProposal($this->fingerprint($items, $roles, $axes), $items, $common, $axes, $problems, $fromSource, $beginning);
    }

    /**
     * Codes of different sources cannot be compared; two codes of one source mean it keeps these products apart.
     *
     * @param  list<GroupItem>  $items
     * @param  callable(Problem, string, string): void  $report
     */
    private function reportSourceCodes(array $items, callable $report): void
    {
        $bySource = [];
        foreach (array_filter(array_column($items, 'sourceCode')) as $code) {
            $bySource[strstr($code->key, '|', true)][$code->key] = $code->text;
        }
        $different = array_filter($bySource, static fn (array $codes): bool => count($codes) > 1);
        if ($different !== []) {
            $report(Problem::SourceSeparates, '', implode('; ', array_map(static fn (array $codes): string => implode(' / ', $codes), $different)));
        }
    }

    /**
     * @param  list<GroupValue|null>  $values
     * @param  callable(Problem, string, string): void  $report
     */
    private function reportOrigin(string $code, array $values, callable $report): void
    {
        $isConflict = $this->reportConflict($code, $values, $report);
        if (! $isConflict && $code !== 'type' && array_any($values, static fn (?GroupValue $value): bool => $value?->from === VariantGroupTrust::Name)) {
            $report(Problem::ReadFromName, $code, self::texts($values));
        }
    }

    /**
     * @param  list<GroupValue|null>  $values
     * @param  callable(Problem, string, string): void  $report
     */
    private function reportConflict(string $code, array $values, callable $report): bool
    {
        $conflicts = array_filter($values, static fn (?GroupValue $value): bool => $value?->other !== null);
        if ($conflicts !== []) {
            $report(Problem::ValueConflict, $code, implode('; ', array_unique(array_map(
                static fn (GroupValue $value): string => __('variant_groups.conflict_detail', $value->from === VariantGroupTrust::Name
                    ? ['name' => $value->text, 'card' => $value->other]
                    : ['name' => $value->other, 'card' => $value->text]),
                $conflicts,
            ))));
        }

        return $conflicts !== [];
    }

    /**
     * @param  list<string>  $axes
     * @param  list<GroupUnit>  $units
     * @param  callable(Problem, string, string): void  $report
     */
    private function reportChoices(array $axes, array $units, callable $report): void
    {
        if ($axes === []) {
            $report(Problem::NothingToChoose, '', '');

            return;
        }
        foreach ($axes as $code) {
            $without = array_filter($units, static fn (GroupUnit $unit): bool => ! isset($unit->values[$code]));
            if ($without !== []) {
                $report(Problem::ChoiceMissing, $code, implode(', ', array_map(static fn (GroupUnit $unit): string => (string) $unit->sku, $without)));
            }
            $this->reportOrigin($code, array_map(static fn (GroupUnit $unit): ?GroupValue => $unit->values[$code] ?? null, $units), $report);
            $field = $this->fields[GroupSettings::fieldCode($code) ?? $code] ?? null;
            if ($field === null || ! $field->isList) {
                $report(Problem::ChoiceNotVariantField, $code, '');
            }
        }
        $same = [];
        foreach ($units as $unit) {
            $same[json_encode(array_map(static fn (string $code): string => $unit->values[$code]->key ?? '', $axes))][] = (string) $unit->sku;
        }
        $same = array_filter($same, static fn (array $skus): bool => count($skus) > 1);
        if ($same !== []) {
            $report(Problem::SameChoice, '', implode('; ', array_map(static fn (array $skus): string => implode(' = ', $skus), $same)));
        }
    }

    /**
     * @param  list<GroupItem>  $items
     * @param  callable(Problem, string, string): void  $report
     */
    private function reportCards(array $items, callable $report): void
    {
        $types = array_unique(array_map(static fn (GroupItem $item): string => $item->cardType ?? __('variant_groups.no_card_type'), $items));
        $expected = $this->settings['card_types'][$items[0]->typeId ?? ''] ?? null;
        if ($expected !== null) {
            $wrong = array_filter($items, static fn (GroupItem $item): bool => $item->cardTypeId !== $expected);
            if ($wrong !== []) {
                $report(Problem::CardTypeWrong, '', implode(', ', $types));
            }
        } elseif (count($types) > 1) {
            $report(Problem::CardTypesDiffer, '', implode(', ', $types));
        } elseif (! str_starts_with((string) $items[0]->typeId, GroupSettings::CARD_TYPE)) {
            $report(Problem::CardTypeUnchecked, '', implode(', ', $types));
        }
    }

    /**
     * Differences the rule says nothing about.
     *
     * @param  list<GroupItem>  $items
     * @param  list<array{code: string, role: string}>  $roles
     * @param  list<string>  $axes
     * @param  callable(Problem, string, string): void  $report
     */
    private function reportRest(array $items, array $roles, array $axes, callable $report): void
    {
        $words = array_unique(array_merge(...array_map(static fn (GroupItem $item): array => $item->unknownWords, $items)));
        $words = array_filter($words, static fn (string $word): bool => array_any($items, static fn (GroupItem $item): bool => ! in_array($word, $item->unknownWords, true)));
        if ($words !== []) {
            $report(Problem::UnknownWords, '', implode(', ', $words));
        }

        $byCode = array_column($roles, 'role', 'code');
        $codes = array_unique(array_merge(...array_map(static fn (GroupItem $item): array => array_keys($item->values), $items)));
        foreach (array_diff($codes, $axes) as $code) {
            $role = Role::tryFrom($byCode[$code] ?? '');
            $values = array_map(static fn (GroupItem $item): ?GroupValue => $item->values[$code] ?? null, $items);
            if (in_array($role, [Role::Match, Role::Ignore], true)) {
                continue;
            }
            // Equal in all products and still doubtful, when the names say something else.
            $this->reportConflict($code, $values, $report);
            // An empty field of a card is not a difference, but a word that only one of the names has is.
            $isRead = array_any($values, static fn (?GroupValue $value): bool => $value?->from === VariantGroupTrust::Name);
            $compared = array_map(static fn (?GroupValue $value): string => $value->key ?? '', $isRead ? $values : array_filter($values));
            if (count(array_unique($compared)) < 2) {
                continue;
            }
            $field = $this->fields[GroupSettings::fieldCode($code) ?? ''] ?? null;
            $problem = match (true) {
                $field === null, $isRead => $role === Role::Differ ? null : Problem::OutsideRule,
                $field->onVariant => null,
                $role === Role::Differ => Problem::NotOnVariant,
                default => Problem::SharedDiffers,
            };
            if ($problem !== null) {
                $report($problem, $code, $field?->isLongText ? '' : self::texts($values));
            }
        }
    }

    /**
     * @param  list<GroupItem>  $items
     * @param  list<array{code: string, role: string}>  $roles
     * @param  list<string>  $axes
     */
    private function fingerprint(array $items, array $roles, array $axes): string
    {
        $match = GroupSettings::codes($roles, Role::Match);
        $value = static fn (?GroupValue $value): array => [$value->key ?? null, $value?->other === null ? null : GroupValue::key($value->other)];
        $facts = array_map(static fn (GroupItem $item): array => [
            $item->id,
            $item->sourceCode?->key,
            $item->cardTypeId,
            array_map(static fn (string $code): array => $value($item->values[$code] ?? null), $match),
            array_map(static fn (GroupUnit $unit): array => [
                $unit->id, array_map(static fn (string $code): array => $value($unit->values[$code] ?? null), $axes),
            ], $item->units),
        ], $items);

        return hash('sha256', json_encode([$match, $axes, $this->settings['card_types'][$items[0]->typeId ?? ''] ?? null, $facts], JSON_THROW_ON_ERROR));
    }

    /** @param list<GroupValue|null> $values */
    private static function texts(array $values): string
    {
        return implode(' / ', array_unique(array_map(static fn (?GroupValue $value): string => $value->text ?? '…', $values)));
    }
}
