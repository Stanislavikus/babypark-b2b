<?php

namespace App\Services\ProductImport;

/**
 * Characteristics a file keeps in one cell or in pairs of columns, each read as a column of its own: «Вага: 5 кг; Ширина: 60 см»,
 * «color=Red,size=M», or «Назва характеристики» beside «Значення характеристики», repeated for every characteristic.
 * The way of finding them is taken from the module SmartImport of UnoPim (github.com/unopim/unopim, MIT License, Copyright Webkul Software).
 */
final class PackedColumns
{
    /** Stands between two values one product has under the same name. The person sees both, and nothing is taken until they are equal. */
    public const string CONFLICT = ' ≠ ';

    /** More names than this in one column are free text, not characteristics. */
    private const int NAMES = 150;

    /** More pairs than this in one cell are a text. */
    private const int PAIRS = 80;

    private const int SAMPLE = 300;

    /** The part of the sampled cells that have to be packed the same way. */
    private const float SHARE = 0.9;

    /** Between the pairs and inside a pair, the first that fits. */
    private const array SIGNS = [["\n", ':'], ['|', '~'], ['|', '='], ['|', ':'], [',', '='], [';', '='], [';', ':']];

    /** Columns told apart only by one of these words. */
    private const string NAME = 'name|names|назва|название|імʼя|имя';

    private const string VALUE = 'values?(?:\s*\(s\))?|значення|значение';

    private const string UNIT = 'unit|units|одиниця(?:[\s_]виміру)?|единица(?:[\s_]измерения)?|од(?:[\s_]вим)?|ед(?:[\s_]изм)?';

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     * @return list<array{labels: array<string, string>, column?: int, items?: string, between?: string, pairs?: list<array{name: int, value: int, unit: int|null}>}> `labels` are the new columns: the name in small letters => the name
     */
    public function find(array $headers, iterable $rows): array
    {
        $pairs = $this->pairsOfColumns($headers);
        $free = array_diff(array_keys($headers), ...array_map(array_values(...), $pairs));
        $named = [];
        $sampled = array_fill_keys($free, 0);
        $fits = $labels = [];
        foreach ($rows as $values) {
            foreach ($pairs as $pair) {
                $name = trim((string) ($values[$pair['name']] ?? ''));
                if ($name !== '' && count($named) <= self::NAMES) {
                    $named[mb_strtolower($name)] ??= $name;
                }
            }
            foreach ($free as $column) {
                $cell = trim((string) ($values[$column] ?? ''));
                if ($cell === '') {
                    continue;
                }
                $isSampled = $sampled[$column] < self::SAMPLE;
                $sampled[$column] += (int) $isSampled;
                foreach (self::SIGNS as $way => [$items, $between]) {
                    // After the sample only the ways that still fit are read, so that a characteristic of a late row is not lost.
                    if (! $isSampled && ($fits[$column][$way] ?? 0) < self::SAMPLE * self::SHARE) {
                        continue;
                    }
                    $found = $this->read($cell, $items, $between);
                    if ($found !== null) {
                        $fits[$column][$way] = ($fits[$column][$way] ?? 0) + (int) $isSampled;
                        $labels[$column][$way] = ($labels[$column][$way] ?? []) + array_map(static fn (array $pair): string => $pair[0], $found);
                    }
                }
            }
        }

        $steps = $named !== [] && count($named) <= self::NAMES ? [['labels' => $named, 'pairs' => $pairs]] : [];
        foreach ($free as $column) {
            $ways = array_keys(array_filter($fits[$column] ?? [], static fn (int $count): bool => $count > 0 && $count >= $sampled[$column] * self::SHARE));
            usort($ways, static fn (int $a, int $b): int => count($labels[$column][$b]) <=> count($labels[$column][$a]) ?: $a <=> $b);
            // One name in every cell is a sentence with a colon.
            if ($ways !== [] && count($labels[$column][$ways[0]]) > 1 && count($labels[$column][$ways[0]]) <= self::NAMES) {
                $steps[] = ['labels' => $labels[$column][$ways[0]], 'column' => $column, 'items' => self::SIGNS[$ways[0]][0], 'between' => self::SIGNS[$ways[0]][1]];
            }
        }

        return $steps;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  list<array<string, mixed>>  $steps
     * @return array<int, string>
     */
    public function headers(array $headers, array $steps): array
    {
        $own = $headers;
        foreach ($steps as $step) {
            foreach ($step['labels'] as $label) {
                // A name the file already has as a column stays apart from it.
                $headers[] = in_array(mb_strtolower($label), array_map(mb_strtolower(...), $own), true) ? ($own[$step['column'] ?? -1] ?? '').' › '.$label : $label;
            }
        }

        return $headers;
    }

    /**
     * @param  array<int, mixed>  $values
     * @param  list<array<string, mixed>>  $steps
     * @return array<int, mixed>
     */
    public function values(array $values, array $steps, int $columns): array
    {
        if ($steps === []) {
            return $values;
        }
        $values = array_pad($values, $columns, '');
        $row = $values;
        foreach ($steps as $step) {
            $found = [];
            if (isset($step['pairs'])) {
                foreach ($step['pairs'] as $pair) {
                    $value = trim((string) ($row[$pair['value']] ?? ''));
                    $unit = $value === '' || $pair['unit'] === null ? '' : trim((string) ($row[$pair['unit']] ?? ''));
                    $key = mb_strtolower(trim((string) ($row[$pair['name']] ?? '')));
                    $found[$key] = self::both($found[$key] ?? '', trim($value.' '.$unit));
                }
            } else {
                $found = array_map(static fn (array $pair): string => $pair[1], $this->read(trim((string) ($row[$step['column']] ?? '')), $step['items'], $step['between']) ?? []);
            }
            foreach (array_keys($step['labels']) as $key) {
                $values[] = $found[$key] ?? '';
            }
        }

        return $values;
    }

    /**
     * @param  array<int, string>  $headers
     * @return list<array{name: int, value: int, unit: int|null}>
     */
    private function pairsOfColumns(array $headers): array
    {
        $found = [];
        foreach ($headers as $column => $header) {
            foreach (['name' => self::NAME, 'value' => self::VALUE, 'unit' => self::UNIT] as $part => $words) {
                $rest = preg_replace('/(?<![\p{L}])(?:'.$words.')(?![\p{L}])/iu', '', $header, 1, $count);
                $rest = (string) preg_replace('/[\s_:.-]+/u', ' ', mb_strtolower((string) $rest));
                // «Назва» alone is the name of the product.
                if ($count === 1 && trim($rest) !== '') {
                    $found[trim($rest)][$part][] = $column;
                    break;
                }
            }
        }
        $pairs = [];
        foreach ($found as $group) {
            // The same headers may repeat for every characteristic: the first name goes with the first value.
            if (count($group['name'] ?? []) !== count($group['value'] ?? [])) {
                continue;
            }
            foreach ($group['name'] ?? [] as $i => $name) {
                $pairs[] = ['name' => $name, 'value' => $group['value'][$i], 'unit' => count($group['unit'] ?? []) === count($group['name']) ? $group['unit'][$i] : null];
            }
        }

        return $pairs;
    }

    /** @return array<string, array{string, string}>|null name in small letters => name and value; null when a part of the cell is no pair */
    private function read(string $cell, string $items, string $between): ?array
    {
        if ($items === "\n") {
            $cell = (string) preg_replace('/<\/(?:li|p|div|tr)>|<br\s*\/?>|\R/iu', "\n", $cell);
            $cell = html_entity_decode(strip_tags($cell));
        }
        if (! str_contains($cell, $between)) {
            return null;
        }
        $parts = array_values(array_filter(array_map(trim(...), explode($items, $cell, self::PAIRS + 1)), static fn (string $part): bool => $part !== ''));
        if (count($parts) > self::PAIRS) {
            return null;
        }
        $pairs = [];
        foreach ($parts as $part) {
            [$label, $value] = array_map(trim(...), [...explode($between, $part, 2), '']);
            if (! str_contains($part, $between) || mb_strlen($label) > 60 || str_starts_with($value, '//') || preg_match('/^\p{L}[\p{L}\d ,._\-\/()\'’ʼ]*$/u', $label) !== 1) {
                return null;
            }
            $key = mb_strtolower($label);
            $pairs[$key] = [$pairs[$key][0] ?? $label, self::both($pairs[$key][1] ?? '', $value)];
        }

        return $pairs;
    }

    private static function both(string $one, string $other): string
    {
        return $one === '' || $other === '' || in_array($other, explode(self::CONFLICT, $one), true) ? ($one === '' ? $other : $one) : $one.self::CONFLICT.$other;
    }
}
