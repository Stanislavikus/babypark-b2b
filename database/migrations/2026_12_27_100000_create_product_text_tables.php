<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Texts of a product for one channel, what to write for one product, and proposed texts that wait for a person. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_channel_texts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->foreignUuid('connector_account_id')->constrained('connector_accounts')->cascadeOnDelete();
            $table->string('field', 64);
            $table->string('locale', 16);
            $table->longText('text');
            $table->string('origin', 32);
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'connector_account_id', 'product_id', 'field', 'locale'], 'pctext_unique');
            $table->foreign(['workspace_id', 'product_id'], 'pctext_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
        });

        Schema::create('product_content_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->json('rules');
            $table->timestamps();

            $table->unique(['workspace_id', 'product_id'], 'pcset_ws_product_unique');
            $table->foreign(['workspace_id', 'product_id'], 'pcset_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
        });

        Schema::create('product_text_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('connector_account_id')->nullable()->constrained('connector_accounts')->cascadeOnDelete();
            $table->json('choice');
            $table->json('pending_ids');
            $table->unsignedBigInteger('current_product_id')->nullable();
            $table->unsignedInteger('products');
            $table->json('ordered');
            $table->decimal('agreed_usd', 12, 6);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->string('failure', 64)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'finished_at'], 'ptrun_ws_finished_index');
        });

        Schema::create('product_text_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->foreignUuid('product_text_run_id')->constrained('product_text_runs')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->foreignUuid('connector_account_id')->nullable()->constrained('connector_accounts')->cascadeOnDelete();
            $table->string('field', 64);
            $table->string('locale', 16);
            $table->longText('before')->nullable();
            $table->string('before_origin', 32)->nullable();
            $table->longText('text')->nullable();
            $table->char('data_hash', 64)->nullable();
            $table->json('other_texts')->nullable();
            $table->string('reason', 64)->nullable();
            $table->string('state', 32);
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'state'], 'ptprop_ws_state_index');
            $table->index(['workspace_id', 'product_id', 'state'], 'ptprop_ws_product_state_index');
            $table->foreign(['workspace_id', 'product_id'], 'ptprop_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_text_proposals');
        Schema::dropIfExists('product_text_runs');
        Schema::dropIfExists('product_content_settings');
        Schema::dropIfExists('product_channel_texts');
    }
};
