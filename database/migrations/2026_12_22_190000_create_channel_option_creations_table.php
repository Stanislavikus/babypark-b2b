<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Journal of list values the merchant asked the platform to add in a sales channel. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_option_creations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('connector_account_id');
            $table->string('external_field_key');
            // Kept without a foreign key: the journal must outlive a deleted Brand.
            $table->string('internal_option_key');
            $table->string('label');
            $table->string('status', 32);
            $table->string('reason', 64)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('external_option_value')->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['workspace_id', 'connector_account_id', 'external_field_key', 'created_at'],
                'choptcr_ws_acc_field_created_index',
            );
            $table->foreign(['workspace_id', 'connector_account_id'], 'choptcr_ws_acc_fk')
                ->references(['workspace_id', 'id'])->on('connector_accounts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_option_creations');
    }
};
