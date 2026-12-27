<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->char('country_code', 2)->nullable()->after('short_description');
            $table->string('website_url', 512)->nullable()->after('country_code');
        });

        Schema::create('brand_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->uuid('brand_id');
            $table->string('host', 253);
            // Empty: the whole site. Otherwise one section of a site that has other owners too.
            $table->string('path', 255)->default('');
            // As it was opened: some sites answer only with www.
            $table->string('url', 512)->nullable();
            $table->string('language', 12)->nullable();
            $table->string('state', 16);
            $table->string('reason', 32);
            $table->string('linked_from', 253)->nullable();
            // False: only for the categories listed in brand_source_categories, for none when the list is empty.
            $table->boolean('for_all_categories')->default(true);
            // Two separate decisions about a confirmed address.
            $table->boolean('takes_facts')->default(false);
            $table->boolean('for_buyers')->default(false);
            // What the check of the opened site against the products has said; null: not checked or not clear.
            $table->boolean('fits')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'host', 'path'], 'brand_sources_brand_address_unique');
            $table->index(['workspace_id', 'brand_id', 'state'], 'brand_sources_ws_brand_state_index');
            $table->foreign(['workspace_id', 'brand_id'], 'brand_sources_ws_brand_fk')
                ->references(['workspace_id', 'id'])->on('brands')->cascadeOnDelete();
        });

        Schema::create('brand_source_categories', function (Blueprint $table): void {
            $table->foreignUuid('brand_source_id')->constrained('brand_sources')->cascadeOnDelete();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('category_id');

            $table->primary(['brand_source_id', 'category_id']);
            $table->foreign(['workspace_id', 'category_id'], 'brand_source_categories_ws_category_fk')
                ->references(['workspace_id', 'id'])->on('categories')->cascadeOnDelete();
        });

        Schema::create('brand_lookups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->uuid('brand_id');
            $table->string('state', 16)->index();
            $table->string('failure', 40)->nullable();
            $table->char('country_code', 2)->nullable();
            $table->string('website_url', 512)->nullable();
            $table->boolean('is_certain')->default(false);
            $table->json('logos')->nullable();
            // What a person has refused is not proposed again.
            $table->json('refused')->nullable();
            $table->timestamp('found_at')->nullable();
            $table->timestamps();

            $table->unique('brand_id', 'brand_lookups_brand_unique');
            $table->foreign(['workspace_id', 'brand_id'], 'brand_lookups_ws_brand_fk')
                ->references(['workspace_id', 'id'])->on('brands')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brand_lookups');
        Schema::dropIfExists('brand_source_categories');
        Schema::dropIfExists('brand_sources');
        Schema::table('brands', function (Blueprint $table): void {
            $table->dropColumn(['country_code', 'website_url']);
        });
    }
};
