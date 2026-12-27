<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_preparations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->json('changes');
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'product_id'], 'pprep_ws_product_unique');
            $table->foreign(['workspace_id', 'product_id'], 'pprep_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_preparations');
    }
};
