<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether new products enter a channel by themselves (ADR-096), and the products a person took out of it.
 * NULL means by hand only, so nothing changes for the channels that exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_configurations', function (Blueprint $table): void {
            $table->json('new_products_rule')->nullable();
        });

        Schema::create('sync_configuration_product_exclusions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->uuid('sync_configuration_id');
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('excluded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['sync_configuration_id', 'product_id'], 'scpe_config_product_unique');
            $table->index(['workspace_id', 'sync_configuration_id'], 'scpe_ws_config_index');
            $table->foreign(['workspace_id', 'sync_configuration_id'], 'scpe_ws_config_fk')
                ->references(['workspace_id', 'id'])->on('sync_configurations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_configuration_product_exclusions');

        Schema::table('sync_configurations', function (Blueprint $table): void {
            $table->dropColumn('new_products_rule');
        });
    }
};
