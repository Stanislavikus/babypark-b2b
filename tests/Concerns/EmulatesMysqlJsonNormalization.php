<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Makes the SQLite test database hand JSON objects back the way MySQL 8 does, so that code which
 * (wrongly) depends on the key order of a stored JSON object fails here and not only on the stand.
 *
 * MySQL normalises a JSON column on every write:
 *  - object keys are re-ordered: shorter keys first, equal length alphabetically (`{"ru": …, "uk": …}`);
 *  - the text gets a space after `:` and `,` (`{"uk": "Коляска"}`).
 * SQLite keeps exactly what was written.
 *
 * The emulation is a pair of triggers per column (after INSERT, after UPDATE of the column) that
 * rewrite the stored object with json_group_object() over the sorted keys. It is meant for columns
 * that hold string values (the localized product text objects and `value_jsonb` of localizable
 * values), and it is rolled back with the test transaction of RefreshDatabase. Call
 * emulateMysqlJsonNormalization() from setUp(), after parent::setUp().
 */
trait EmulatesMysqlJsonNormalization
{
    protected function emulateMysqlJsonNormalization(): void
    {
        // The triggers are SQLite SQL. On MySQL the database normalises JSON itself, and the parent
        // test classes already run there for real, so the emulating copies add nothing.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite-only emulation of MySQL JSON normalization; MySQL does this natively.');
        }

        $targets = [
            'products' => ['name_translations', 'description_translations', 'meta_title_translations', 'meta_description_translations'],
            'product_field_values' => ['value_jsonb'],
            'variant_field_values' => ['value_jsonb'],
        ];

        foreach ($targets as $table => $columns) {
            foreach ($columns as $column) {
                foreach (['insert' => 'AFTER INSERT', 'update' => 'AFTER UPDATE OF '.$column] as $name => $event) {
                    $trigger = "emulate_mysql_json_{$table}_{$column}_{$name}";

                    DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
                    DB::statement(
                        "CREATE TRIGGER {$trigger} {$event} ON {$table} "
                        ."WHEN NEW.{$column} IS NOT NULL AND json_valid(NEW.{$column}) AND json_type(NEW.{$column}) = 'object' "
                        ."BEGIN UPDATE {$table} SET {$column} = ("
                        ."SELECT replace(replace(coalesce(json_group_object(key, value), '{}'), '\":\"', '\": \"'), '\",\"', '\", \"') "
                        ."FROM (SELECT key, value FROM json_each(NEW.{$column}) ORDER BY length(key), key)"
                        .') WHERE id = NEW.id; END',
                    );
                }
            }
        }
    }
}
