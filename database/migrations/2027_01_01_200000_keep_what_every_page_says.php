<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What every read page says about a product, so that a later search adds pages and the whole evidence is weighed again. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_characteristic_pages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            // Of which goods the page was asked: the card may become a card of another model later.
            $table->char('identity', 40);
            $table->char('url_hash', 40);
            $table->text('url');
            $table->text('name');
            $table->string('role', 20);
            $table->string('model');
            // Characteristics the page was asked about, with their settings: a silent page is not paid for again.
            $table->json('asked');
            $table->json('stated');
            $table->timestamps();

            $table->unique(['workspace_id', 'product_id', 'identity', 'url_hash'], 'pcharpage_ws_product_url_unique');
            $table->foreign(['workspace_id', 'product_id'], 'pcharpage_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
        });
        Schema::table('product_characteristics', function (Blueprint $table): void {
            $table->char('identity', 40)->nullable()->after('proven_by');
        });
    }

    public function down(): void
    {
        Schema::table('product_characteristics', fn (Blueprint $table) => $table->dropColumn('identity'));
        Schema::dropIfExists('product_characteristic_pages');
    }
};
