<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('data_source_id');
            $table->string('external_model', 64);
            $table->string('external_id', 64);
            $table->string('external_uid', 64)->nullable();
            $table->string('parent_external_id', 64)->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('sku', 255)->nullable();
            $table->string('barcode', 64)->nullable();
            $table->string('source_state', 16)->default('active');
            $table->string('conflict_code', 64)->nullable();
            $table->timestamp('source_updated_at')->nullable();
            $table->char('source_hash', 64)->nullable();
            $table->json('source_snapshot')->nullable();
            $table->char('accepted_hash', 64)->nullable();
            $table->json('accepted_snapshot')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->unsignedSmallInteger('missing_streak')->default(0);
            $table->timestamps();

            $table->unique(
                ['workspace_id', 'data_source_id', 'external_model', 'external_id'],
                'srec_ws_ds_model_ext_unique',
            );
            $table->unique(['workspace_id', 'id'], 'srec_ws_id_unique');
            $table->unique(
                ['workspace_id', 'data_source_id', 'external_model', 'product_id'],
                'srec_ws_ds_model_prod_unique',
            );
            $table->unique(
                ['workspace_id', 'data_source_id', 'external_model', 'product_variant_id'],
                'srec_ws_ds_model_var_unique',
            );
            $table->index(['workspace_id', 'data_source_id', 'source_state'], 'srec_ws_ds_state_index');
            $table->index(['workspace_id', 'data_source_id', 'sku'], 'srec_ws_ds_sku_index');
            $table->index(['workspace_id', 'data_source_id', 'barcode'], 'srec_ws_ds_barcode_index');
            $table->index(['workspace_id', 'product_id'], 'srec_ws_product_index');
            $table->index(['workspace_id', 'product_variant_id'], 'srec_ws_variant_index');
        });

        Schema::table('source_records', function (Blueprint $table): void {
            $table->foreign(
                ['workspace_id', 'data_source_id'],
                'srec_ws_ds_fk',
            )->references(['workspace_id', 'id'])->on('data_sources')->restrictOnDelete();

            $table->foreign(
                ['workspace_id', 'product_id'],
                'srec_ws_product_fk',
            )->references(['workspace_id', 'id'])->on('products')->restrictOnDelete();

            $table->foreign(
                ['workspace_id', 'product_variant_id'],
                'srec_ws_variant_fk',
            )->references(['workspace_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        Schema::create('source_sync_cursors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('data_source_id');
            $table->string('scope', 64);
            $table->json('cursor')->nullable();
            $table->string('state', 24)->default('idle');
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamp('last_full_reconcile_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error_message', 500)->nullable();
            $table->string('lock_token', 64)->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'data_source_id', 'scope'], 'sscur_ws_ds_scope_unique');
            $table->unique(['workspace_id', 'id'], 'sscur_ws_id_unique');
        });

        Schema::table('source_sync_cursors', function (Blueprint $table): void {
            $table->foreign(
                ['workspace_id', 'data_source_id'],
                'sscur_ws_ds_fk',
            )->references(['workspace_id', 'id'])->on('data_sources')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (Schema::hasTable('source_sync_cursors')) {
            Schema::table('source_sync_cursors', function (Blueprint $table) use ($driver): void {
                if ($driver === 'mysql') {
                    $table->dropForeign('sscur_ws_ds_fk');
                } else {
                    $table->dropForeign(['workspace_id', 'data_source_id']);
                }
            });

            Schema::dropIfExists('source_sync_cursors');
        }

        if (Schema::hasTable('source_records')) {
            Schema::table('source_records', function (Blueprint $table) use ($driver): void {
                if ($driver === 'mysql') {
                    $table->dropForeign('srec_ws_variant_fk');
                    $table->dropForeign('srec_ws_product_fk');
                    $table->dropForeign('srec_ws_ds_fk');
                } else {
                    $table->dropForeign(['workspace_id', 'product_variant_id']);
                    $table->dropForeign(['workspace_id', 'product_id']);
                    $table->dropForeign(['workspace_id', 'data_source_id']);
                }
            });

            Schema::dropIfExists('source_records');
        }
    }
};
