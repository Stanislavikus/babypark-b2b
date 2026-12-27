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
            $table->string('language', 12)->nullable();
            $table->string('state', 16);
            $table->string('reason', 32);
            $table->string('linked_from', 253)->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'host', 'path'], 'brand_sources_brand_address_unique');
            $table->index(['workspace_id', 'brand_id', 'state'], 'brand_sources_ws_brand_state_index');
            $table->foreign(['workspace_id', 'brand_id'], 'brand_sources_ws_brand_fk')
                ->references(['workspace_id', 'id'])->on('brands')->cascadeOnDelete();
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
        Schema::dropIfExists('brand_sources');
        Schema::table('brands', function (Blueprint $table): void {
            $table->dropColumn(['country_code', 'website_url']);
        });
    }
};
