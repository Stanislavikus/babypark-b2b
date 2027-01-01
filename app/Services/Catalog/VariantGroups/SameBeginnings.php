<?php

namespace App\Services\Catalog\VariantGroups;

use App\Enums\VariantGroupRole as Role;

/**
 * Products the rule keeps apart only because the supplier wrote something after the model: «Guardian Pro 2 Ocean» and
 * «Guardian Pro 2 Sand». Everything else the rule compares has to be equal. It finds questions, not groups.
 */
final readonly class SameBeginnings
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings) {}

    /**
     * @param  list<GroupItem>  $items
     * @param  array<int, non-empty-list<GroupItem>>  $byRule  groups the rule has found: a question may add to one of them and never joins two
     * @return list<array{beginning: string, items: list<GroupItem>, rule: int|null}>
     */
    public function find(array $items, array $byRule): array
    {
        $grouped = [];
        foreach ($byRule as $index => $group) {
            foreach ($group as $item) {
                $grouped[$item->id] = $index;
            }
        }
        $words = $names = $exact = [];
        foreach ($items as $item) {
            $family = $this->family($item);
            if ($family === null) {
                continue;
            }
            [$model, $rest] = $this->words($item);
            if ($model === []) {
                continue;
            }
            $words[$item->id] = [$family, $model, $rest];
            $all = array_map(mb_strtolower(...), [...$model, ...$rest]);
            foreach (array_keys($all) as $last) {
                $names[$family][implode(' ', array_slice($all, 0, $last + 1))][implode(' ', $all)] = true;
            }
            if (isset($grouped[$item->id])) {
                $exact[$family][implode(' ', array_map(mb_strtolower(...), $model))] ??= $grouped[$item->id];
            }
        }

        $found = [];
        foreach ($items as $item) {
            if (isset($grouped[$item->id]) || ! isset($words[$item->id])) {
                continue;
            }
            [$family, $model, $rest] = $words[$item->id];
            $beginning = $this->longest([...$model, ...$rest], count($model), $names[$family]);
            if ($beginning !== null) {
                $found[$family][mb_strtolower($beginning)][] = ['item' => $item, 'text' => $beginning];
            }
        }

        $questions = [];
        foreach ($found as $family => $beginnings) {
            foreach ($beginnings as $key => $rows) {
                $rule = $exact[$family][$key] ?? null;
                $group = [...($rule === null ? [] : $byRule[$rule]), ...array_column($rows, 'item')];
                if (count($group) > 1) {
                    $questions[] = ['beginning' => $rows[0]['text'], 'items' => $group, 'rule' => $rule];
                }
            }
        }

        return $questions;
    }

    /**
     * @param  list<string>  $words
     * @param  int  $model  how many of them are of the model, the rest was read as something else
     * @param  array<string, array<string, true>>  $names  beginning => names that have it
     */
    private function longest(array $words, int $model, array $names): ?string
    {
        for ($length = count($words); $length > 0; $length--) {
            $beginning = implode(' ', array_slice($words, 0, $length));
            if (count($names[mb_strtolower($beginning)]) < 2) {
                continue;
            }
            $next = $words[$length] ?? '';

            // A number or a short code after the beginning names another model: «Pro 2», «Rodi AP».
            return preg_match('/\d/', $next) === 1 || ($length < $model && preg_match('/^\p{Lu}{1,3}$/u', $next) === 1) ? null : $beginning;
        }

        return null;
    }

    /** What has to be equal besides the model. Null when the rule compares no model or a value is missing. */
    private function family(GroupItem $item): ?string
    {
        $match = GroupSettings::codes(GroupSettings::rolesFor($this->settings, $item->typeId), Role::Match);
        $others = array_diff($match, ['model', 'words']);
        if (count($others) === count($match) || ! in_array('brand', $others, true)) {
            return null;
        }
        $values = [];
        foreach ($others as $code) {
            if (! isset($item->values[$code])) {
                return null;
            }
            $values[] = [$code, $item->values[$code]->key];
        }

        return json_encode($values, JSON_THROW_ON_ERROR);
    }

    /** @return array{0: list<string>, 1: list<string>} words of the model and the version, then the others, each group in its own order */
    private function words(GroupItem $item): array
    {
        $facts = $item->facts;
        $split = static fn (?string $text): array => array_values(array_filter(
            preg_split('/[\s,;()«»"“”]+/u', (string) $text, flags: PREG_SPLIT_NO_EMPTY) ?: [],
            static fn (string $word): bool => preg_match('/[\p{L}\p{N}]/u', $word) === 1,
        ));
        $ofField = array_filter($facts->values, static fn (array $word): bool => $word['field'] !== '');

        return [
            [...$split($item->values['model']->text ?? null), ...$split($item->values['words']->text ?? null)],
            $split(implode(' ', [...$facts->extra, ...array_column($ofField, 'found'), (string) $facts->originalColor, implode(' ', array_map(static fn (array $texts): string => (string) reset($texts), $facts->tail))])),
        ];
    }
}
