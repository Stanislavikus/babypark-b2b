<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! $this->indexExists('adobe_product_attribute_sets', 'apas_ws_id_unique')) {
            Schema::table('adobe_product_attribute_sets', function (Blueprint $table): void {
                $table->unique(['workspace_id', 'id'], 'apas_ws_id_unique');
            });
        }

        Schema::table('field_mappings', function (Blueprint $table): void {
            $table->uuid('adobe_product_attribute_set_id')->nullable()->after('external_field_key');
            $table->string('attribute_set_scope_key', 36)
                ->virtualAs("coalesce(adobe_product_attribute_set_id, '')");

            $table->index(['workspace_id', 'adobe_product_attribute_set_id'], 'fm_ws_set_index');

            $table->unique(
                ['sync_configuration_id', 'field_binding_id', 'attribute_set_scope_key'],
                'fm_config_binding_scope_unique',
            );
            $table->unique(
                ['sync_configuration_id', 'external_field_key', 'attribute_set_scope_key'],
                'fm_config_external_key_scope_unique',
            );

            $table->foreign(
                ['workspace_id', 'adobe_product_attribute_set_id'],
                'fm_ws_set_fk',
            )->references(['workspace_id', 'id'])
                ->on('adobe_product_attribute_sets')
                ->restrictOnDelete();

            $table->dropUnique('fm_config_binding_unique');
            $table->dropUnique('fm_config_external_key_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('field_mappings')->whereNotNull('adobe_product_attribute_set_id')->exists()) {
            throw new RuntimeException(
                'Cannot roll back field mapping attribute-set scope while set-scoped field_mappings rows exist.',
            );
        }

        $driver = Schema::getConnection()->getDriverName();

        Schema::table('field_mappings', function (Blueprint $table) use ($driver): void {
            if ($driver === 'mysql') {
                $table->dropForeign('fm_ws_set_fk');
            } else {
                $table->dropForeign(['workspace_id', 'adobe_product_attribute_set_id']);
            }

            $table->dropUnique('fm_config_binding_scope_unique');
            $table->dropUnique('fm_config_external_key_scope_unique');
            $table->dropIndex('fm_ws_set_index');
            $table->dropColumn('attribute_set_scope_key');
            $table->dropColumn('adobe_product_attribute_set_id');

            $table->unique(['sync_configuration_id', 'field_binding_id'], 'fm_config_binding_unique');
            $table->unique(['sync_configuration_id', 'external_field_key'], 'fm_config_external_key_unique');
        });

        if ($this->indexExists('adobe_product_attribute_sets', 'apas_ws_id_unique')) {
            Schema::table('adobe_product_attribute_sets', function (Blueprint $table): void {
                $table->dropUnique('apas_ws_id_unique');
            });
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();

        if ($driver === 'sqlite') {
            $rows = $connection->select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        $database = $connection->getDatabaseName();
        $result = $connection->select(
            'SELECT 1 FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ? LIMIT 1',
            [$database, $table, $indexName],
        );

        return $result !== [];
    }
};
