<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_brand_mappings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('data_source_id');
            $table->string('external_id', 64);
            $table->string('external_name', 255);
            $table->uuid('brand_id');
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'data_source_id', 'external_id'], 'srcbrand_ws_ds_external_unique');
            $table->foreign(['workspace_id', 'data_source_id'], 'srcbrand_ws_ds_fk')
                ->references(['workspace_id', 'id'])->on('data_sources')->restrictOnDelete();
            $table->foreign(['workspace_id', 'brand_id'], 'srcbrand_ws_brand_fk')
                ->references(['workspace_id', 'id'])->on('brands')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_brand_mappings');
    }
};
