<?php

namespace App\Services\Localization;

use Illuminate\Support\Facades\DB;

/**
 * Audit (and, only on explicit instruction, repair) of the locale KEYS inside localizable dynamic
 * values: `product_field_values.value_jsonb` / `variant_field_values.value_jsonb` of every
 * FieldDefinition with is_localizable = true. Their keys must be content locale codes
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §12).
 *
 * The audit never guesses: report() only reads; apply() moves exactly the keys it is told to
 * (`en:uk` = "move values stored under en to uk") and nothing else.
 */
final class LocalizedKeyAudit
{
    private const TABLES = [
        'product' => 'product_field_values',
        'variant' => 'variant_field_values',
    ];

    public function __construct(private readonly ContentLocaleResolver $locales, private readonly int $chunkSize = 500) {}

    /**
     * One entry per DISTINCT key: how many value rows hold it.
     *
     * @return array{keys: array<string, array{product: int, variant: int, total: int, supported: bool}>, rows_scanned: int, rows_malformed: int}
     */
    public function report(): array
    {
        $keys = [];
        $scanned = 0;
        $malformed = 0;

        foreach (self::TABLES as $kind => $table) {
            $this->eachRow($table, function (object $row, ?array $map) use (&$keys, &$scanned, &$malformed, $kind): void {
                $scanned++;

                if ($map === null) {
                    $malformed++;

                    return;
                }

                foreach (array_keys($map) as $key) {
                    $key = (string) $key;
                    $keys[$key] ??= ['product' => 0, 'variant' => 0, 'total' => 0, 'supported' => $this->locales->isSupported($key)];
                    $keys[$key][$kind]++;
                    $keys[$key]['total']++;
                }
            });
        }

        ksort($keys);

        return ['keys' => $keys, 'rows_scanned' => $scanned, 'rows_malformed' => $malformed];
    }

    /**
     * Move the values of each `from` key to its `to` key, row by row, each row in its own
     * transaction under a row lock. A row is moved only when `to` is absent or empty; otherwise it is
     * reported as a conflict and left untouched. Re-running finds nothing left to move.
     *
     * @param  array<string, string>  $map  from => to
     * @return array{moved: array<string, int>, conflicts: list<array{table: string, id: int, workspace_id: string, field_binding_id: string, from: string, to: string}>, dry_run: bool}
     */
    public function apply(array $map, bool $dryRun): array
    {
        $moved = [];
        $conflicts = [];

        foreach ($map as $from => $to) {
            $pair = $from.':'.$to;
            $moved[$pair] = 0;

            foreach (self::TABLES as $table) {
                foreach ($this->rowIdsHavingKey($table, (string) $from) as $id) {
                    DB::transaction(function () use ($table, $id, $from, $to, $pair, $dryRun, &$moved, &$conflicts): void {
                        $row = DB::table($table)->where('id', $id)->lockForUpdate()->first();
                        $values = $row === null ? null : $this->decode($row->value_jsonb);

                        if ($values === null || ! array_key_exists($from, $values)) {
                            return;
                        }

                        $target = $values[$to] ?? null;
                        if ($target !== null && $target !== '') {
                            $conflicts[] = [
                                'table' => $table,
                                'id' => (int) $id,
                                'workspace_id' => (string) $row->workspace_id,
                                'field_binding_id' => (string) $row->field_binding_id,
                                'from' => (string) $from,
                                'to' => (string) $to,
                            ];

                            return;
                        }

                        $moved[$pair]++;

                        if ($dryRun) {
                            return;
                        }

                        $values[$to] = $values[$from];
                        unset($values[$from]);

                        DB::table($table)->where('id', $id)->update([
                            'value_jsonb' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                            'updated_at' => now(),
                        ]);
                    });
                }
            }
        }

        return ['moved' => $moved, 'conflicts' => $conflicts, 'dry_run' => $dryRun];
    }

    /** @return list<int> */
    private function rowIdsHavingKey(string $table, string $key): array
    {
        $ids = [];

        $this->eachRow($table, function (object $row, ?array $map) use (&$ids, $key): void {
            if ($map !== null && array_key_exists($key, $map)) {
                $ids[] = (int) $row->id;
            }
        });

        return $ids;
    }

    /**
     * @param  callable(object, ?array<string, mixed>): void  $callback
     */
    private function eachRow(string $table, callable $callback): void
    {
        DB::table($table.' as v')
            ->join('field_bindings as b', 'b.id', '=', 'v.field_binding_id')
            ->join('field_definitions as d', 'd.id', '=', 'b.field_definition_id')
            ->where('d.is_localizable', true)
            ->whereNotNull('v.value_jsonb')
            ->select(['v.id', 'v.value_jsonb'])
            ->orderBy('v.id')
            ->chunkById($this->chunkSize, function ($rows) use ($callback): void {
                foreach ($rows as $row) {
                    $callback($row, $this->decode($row->value_jsonb));
                }
            }, 'v.id', 'id');
    }

    /** @return ?array<string, mixed> null when the JSON is not an object/array */
    private function decode(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
