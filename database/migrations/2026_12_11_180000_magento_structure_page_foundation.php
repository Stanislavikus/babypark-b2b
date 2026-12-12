<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connector_category_mappings', function (Blueprint $table): void {
            $table->uuid('adobe_product_attribute_set_id')->nullable()->after('external_category_id');

            $table->foreign(
                ['workspace_id', 'connector_account_id', 'adobe_product_attribute_set_id'],
                'ccm_ws_account_set_fk',
            )->references(['workspace_id', 'connector_account_id', 'id'])
                ->on('adobe_product_attribute_sets')
                ->restrictOnDelete();
        });

        Schema::create('connector_structure_refresh_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('connector_account_id');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->string('status', 32);
            $table->text('error_message')->nullable();
            $table->json('diff_counts')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->foreign(
                ['workspace_id', 'connector_account_id'],
                'csrr_ws_account_fk',
            )->references(['workspace_id', 'id'])
                ->on('connector_accounts')
                ->restrictOnDelete();

            $table->index(
                ['workspace_id', 'connector_account_id', 'started_at'],
                'csrr_ws_account_started_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_structure_refresh_runs');

        $driver = Schema::getConnection()->getDriverName();

        Schema::table('connector_category_mappings', function (Blueprint $table) use ($driver): void {
            if ($driver === 'mysql') {
                $table->dropForeign('ccm_ws_account_set_fk');
            } else {
                $table->dropForeign(['workspace_id', 'connector_account_id', 'adobe_product_attribute_set_id']);
            }

            $table->dropColumn('adobe_product_attribute_set_id');
        });
    }
};
