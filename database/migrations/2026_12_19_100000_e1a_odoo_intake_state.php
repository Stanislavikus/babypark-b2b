<?php

use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Models\ConnectorDefinition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('source_records') && ! Schema::hasColumn('source_records', 'intake_state')) {
            Schema::table('source_records', function (Blueprint $table): void {
                $table->string('intake_state', 16)->default('queued')->after('source_state');
                $table->index(
                    ['workspace_id', 'data_source_id', 'intake_state', 'source_state'],
                    'srec_ws_ds_intake_state_index',
                );
            });
        }

        ConnectorDefinition::query()->firstOrCreate(
            ['code' => 'odoo'],
            [
                'name' => 'Odoo',
                'direction' => ConnectorDirection::Both,
                'status' => ConnectorDefinitionStatus::Draft,
            ],
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('source_records') || ! Schema::hasColumn('source_records', 'intake_state')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        Schema::table('source_records', function (Blueprint $table) use ($driver): void {
            if ($driver === 'mysql') {
                $table->dropIndex('srec_ws_ds_intake_state_index');
            } else {
                $table->dropIndex(['workspace_id', 'data_source_id', 'intake_state', 'source_state']);
            }

            $table->dropColumn('intake_state');
        });
    }
};
