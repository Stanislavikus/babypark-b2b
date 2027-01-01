<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What buyers say about a model on the internet. A lookup belongs to a model, not to a card: cards of one model in
 * several colours share the answer, and nothing is paid for twice. Names of reviewers are not stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buyer_voice_lookups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('model_key', 191);
            $table->string('brand', 120);
            $table->string('model', 160);
            $table->char('country', 2);
            $table->string('state', 16);
            $table->string('failure', 32)->nullable();
            // Number of the request waiting in the queue of the service.
            $table->string('task_id', 64)->nullable();
            $table->string('found_id', 64)->nullable();
            $table->string('found_title', 500)->nullable();
            $table->unsignedInteger('found_reviews')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'kind', 'country', 'model_key'], 'buyvoice_ws_model_unique');
            $table->unique(['workspace_id', 'id'], 'buyvoice_ws_id_unique');
        });

        Schema::create('buyer_voice_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->uuid('buyer_voice_lookup_id');
            $table->text('text');
            $table->string('title', 500)->nullable();
            // Null when the source gives no rating. It is never filled in.
            $table->decimal('rating', 4, 2)->nullable();
            $table->decimal('rating_max', 5, 2)->nullable();
            $table->string('source_name', 191)->nullable();
            $table->text('source_url')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->char('fingerprint', 64);
            $table->timestamps();

            $table->unique(['buyer_voice_lookup_id', 'fingerprint'], 'buyvoicerec_fingerprint_unique');
            $table->foreign(['workspace_id', 'buyer_voice_lookup_id'], 'buyvoicerec_ws_lookup_fk')
                ->references(['workspace_id', 'id'])->on('buyer_voice_lookups')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buyer_voice_records');
        Schema::dropIfExists('buyer_voice_lookups');
    }
};
