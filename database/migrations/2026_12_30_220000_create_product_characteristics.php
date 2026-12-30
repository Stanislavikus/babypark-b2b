<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The result of a search for characteristics with its sources. The value itself stays in the field of the product. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_characteristics', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->foreignUuid('field_definition_id')->constrained('field_definitions')->cascadeOnDelete();
            $table->string('state', 20);
            $table->text('value')->nullable();
            $table->string('level', 20)->nullable();
            // Every value that was stated, best first, with its pages and quotes.
            $table->json('candidates')->nullable();
            // What this result has put into the card and what stood there before.
            $table->json('written')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('searched_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'product_id', 'field_definition_id'], 'pchar_ws_product_field_unique');
            $table->foreign(['workspace_id', 'product_id'], 'pchar_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_characteristics');
    }
};
