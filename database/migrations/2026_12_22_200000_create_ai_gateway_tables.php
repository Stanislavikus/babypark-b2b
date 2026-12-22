<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_workspace_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->unique('aiws_ws_unique')->constrained('workspaces')->restrictOnDelete();
            $table->boolean('is_enabled')->default(false);
            $table->decimal('budget_total_usd', 12, 4)->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->string('driver', 32);
            $table->string('label', 120);
            $table->text('credentials');
            $table->boolean('is_enabled')->default(false);
            $table->json('settings')->nullable();
            $table->timestamp('last_check_at')->nullable();
            $table->string('last_check_status', 32)->nullable();
            $table->timestamp('models_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'label'], 'aiconn_ws_label_unique');
            $table->unique(['workspace_id', 'id'], 'aiconn_ws_id_unique');
        });

        Schema::create('ai_models', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('ai_connection_id');
            $table->string('model_id', 160);
            $table->string('display_name', 200);
            $table->decimal('input_price_per_mtok', 12, 6)->nullable();
            $table->decimal('output_price_per_mtok', 12, 6)->nullable();
            $table->string('price_source', 16)->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->string('source', 16);
            $table->json('capabilities')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['ai_connection_id', 'model_id'], 'aimodel_conn_model_unique');
            $table->unique(['workspace_id', 'id'], 'aimodel_ws_id_unique');
            $table->foreign(['workspace_id', 'ai_connection_id'], 'aimodel_ws_conn_fk')
                ->references(['workspace_id', 'id'])->on('ai_connections')->restrictOnDelete();
        });

        Schema::create('ai_usage_ledger', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('ai_connection_id');
            $table->uuid('ai_model_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->uuid('batch_id');
            $table->string('task', 32);
            $table->string('driver', 32);
            $table->string('model_id', 160)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('thinking_tokens')->nullable();
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->string('outcome', 32);
            $table->string('failure', 32)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('prompt_version', 64)->nullable();
            $table->char('request_hash', 64);
            $table->timestamps();

            $table->index(['workspace_id', 'created_at'], 'aiusage_ws_created_index');
            $table->index(['outcome', 'created_at'], 'aiusage_outcome_created_index');
            $table->foreign(['workspace_id', 'ai_connection_id'], 'aiusage_ws_conn_fk')
                ->references(['workspace_id', 'id'])->on('ai_connections')->restrictOnDelete();
            $table->foreign(['workspace_id', 'ai_model_id'], 'aiusage_ws_model_fk')
                ->references(['workspace_id', 'id'])->on('ai_models')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_ledger');
        Schema::dropIfExists('ai_models');
        Schema::dropIfExists('ai_connections');
        Schema::dropIfExists('ai_workspace_settings');
    }
};
