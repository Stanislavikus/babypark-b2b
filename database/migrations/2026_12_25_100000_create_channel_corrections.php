<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_corrections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('connector_account_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->unsignedInteger('products_count')->default(0);
            $table->unsignedInteger('problems_count')->default(0);
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'connector_account_id', 'created_at'], 'chc_ws_account_created_index');
            $table->foreign(['workspace_id', 'connector_account_id'], 'chc_ws_account_fk')
                ->references(['workspace_id', 'id'])->on('connector_accounts')->restrictOnDelete();
        });

        Schema::create('channel_correction_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->foreignUuid('channel_correction_id')->constrained('channel_corrections')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('field', 16);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('before_label')->nullable();
            $table->text('after_label')->nullable();
            $table->text('reason')->nullable();
            $table->string('outcome_before', 16)->nullable();
            $table->unsignedInteger('lost_fields_before')->nullable();
            $table->json('checks_before')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['channel_correction_id', 'product_id'], 'chcc_correction_product_index');
            $table->foreign(['workspace_id', 'product_id'], 'chcc_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign('category_id', 'chcc_category_fk')->references('id')->on('categories')->cascadeOnDelete();
        });

        Schema::create('channel_proposal_rejections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('connector_account_id');
            $table->unsignedBigInteger('product_id');
            $table->string('field', 16);
            $table->string('proposed_value', 64);
            $table->timestamps();

            $table->unique(['connector_account_id', 'product_id', 'field', 'proposed_value'], 'chpr_account_product_value_unique');
            $table->foreign(['workspace_id', 'connector_account_id'], 'chpr_ws_account_fk')
                ->references(['workspace_id', 'id'])->on('connector_accounts')->restrictOnDelete();
            $table->foreign(['workspace_id', 'product_id'], 'chpr_ws_product_fk')
                ->references(['workspace_id', 'id'])->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_proposal_rejections');
        Schema::dropIfExists('channel_correction_changes');
        Schema::dropIfExists('channel_corrections');
    }
};
