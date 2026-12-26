<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->string('code', 64);
            $table->string('type', 32);
            $table->string('name', 255);
            $table->json('settings')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['workspace_id', 'code'], 'ds_ws_code_unique');
            $table->unique(['workspace_id', 'id'], 'ds_ws_id_unique');
        });

        Schema::create('source_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('data_source_id');
            $table->string('external_id', 255);
            $table->string('parent_external_id', 255)->nullable();
            $table->string('name', 255);
            $table->json('localized_names')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamp('missing_since')->nullable();
            $table->timestamps();

            $table->unique(
                ['workspace_id', 'data_source_id', 'external_id'],
                'srccat_ws_ds_external_unique',
            );
            $table->index(
                ['workspace_id', 'data_source_id', 'parent_external_id'],
                'srccat_ws_ds_parent_index',
            );
            $table->unique(['workspace_id', 'id'], 'srccat_ws_id_unique');
        });

        Schema::table('source_categories', function (Blueprint $table): void {
            $table->foreign(
                ['workspace_id', 'data_source_id'],
                'srccat_ws_ds_fk',
            )->references(['workspace_id', 'id'])->on('data_sources')->restrictOnDelete();
        });

        Schema::create('product_source_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->uuid('source_category_id');
            $table->timestamps();

            $table->unique(
                ['workspace_id', 'product_id', 'source_category_id'],
                'psc_ws_product_sc_unique',
            );
        });

        Schema::table('product_source_categories', function (Blueprint $table): void {
            $table->foreign(
                ['workspace_id', 'product_id'],
                'psc_ws_product_fk',
            )->references(['workspace_id', 'id'])->on('products')->restrictOnDelete();

            $table->foreign(
                ['workspace_id', 'source_category_id'],
                'psc_ws_sc_fk',
            )->references(['workspace_id', 'id'])->on('source_categories')->restrictOnDelete();
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->uuid('data_source_id')->nullable()->after('category_id');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->foreign(
                ['workspace_id', 'data_source_id'],
                'prod_ws_ds_fk',
            )->references(['workspace_id', 'id'])->on('data_sources')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (Schema::hasColumn('products', 'data_source_id')) {
            Schema::table('products', function (Blueprint $table) use ($driver): void {
                if ($driver === 'mysql') {
                    $table->dropForeign('prod_ws_ds_fk');
                } else {
                    $table->dropForeign(['workspace_id', 'data_source_id']);
                }

                $table->dropColumn('data_source_id');
            });
        }

        Schema::dropIfExists('product_source_categories');
        Schema::dropIfExists('source_categories');
        Schema::dropIfExists('data_sources');
    }
};
