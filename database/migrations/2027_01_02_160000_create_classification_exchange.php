<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who receives the categories of products, for which products, and what was sent. Nothing is sent until a person allows it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classification_receivers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('data_source_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUuid('connector_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('environment', 16)->default('test');
            $table->string('status', 16)->default('off');
            $table->string('stop_reason', 40)->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->timestamp('paused_until')->nullable();
            $table->timestamps();
        });

        Schema::create('classification_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->index();
            $table->foreignUuid('receiver_id')->constrained('classification_receivers')->cascadeOnDelete();
            // Null for a closed connection, so the database keeps a single open one.
            $table->boolean('is_open')->nullable()->default(true);
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['receiver_id', 'is_open'], 'classification_connections_open');
        });

        Schema::create('classification_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->index();
            $table->foreignUuid('receiver_id')->constrained('classification_receivers')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->index();
            $table->uuid('source_record_id')->index();
            $table->unsignedInteger('template_id');
            $table->boolean('is_open')->nullable()->default(true);
            $table->unsignedBigInteger('opened_by')->nullable();
            $table->string('close_reason', 40)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['receiver_id', 'template_id', 'is_open'], 'classification_links_open_template');
            $table->unique(['receiver_id', 'product_id', 'is_open'], 'classification_links_open_product');
        });

        Schema::create('classification_deliveries', function (Blueprint $table): void {
            // The id is the request_id the receiver sees.
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->index();
            $table->foreignUuid('connection_id')->constrained('classification_connections')->cascadeOnDelete();
            $table->foreignUuid('link_id')->nullable()->constrained('classification_links')->cascadeOnDelete();
            // "tree" or the id of the link: versions are counted inside a stream.
            $table->string('stream', 36);
            $table->unsignedInteger('version');
            $table->uuid('batch_id')->nullable();
            $table->mediumText('body')->nullable();
            $table->string('status', 16)->default('waiting');
            $table->string('reason', 60)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->json('receipt')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->unique(['connection_id', 'stream', 'version'], 'classification_deliveries_version');
            $table->index(['connection_id', 'status'], 'classification_deliveries_status');
        });

        Schema::create('classification_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->index();
            $table->foreignUuid('connection_id')->constrained('classification_connections')->cascadeOnDelete();
            $table->unsignedInteger('tree_version');
            $table->unsignedInteger('links');
            $table->boolean('is_matched');
            $table->json('differences');
            $table->timestamp('created_at');
        });

        Schema::create('odoo_status_holds', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->index();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('reason', 40);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['odoo_status_holds', 'classification_reconciliations', 'classification_deliveries', 'classification_links', 'classification_connections', 'classification_receivers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
