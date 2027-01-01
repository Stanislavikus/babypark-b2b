<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_write_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->uuid('data_source_id');
            $table->uuid('source_record_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('external_id', 64);
            $table->string('operation', 32);
            $table->uuid('request_id')->unique();
            $table->char('payload_hash', 64);
            $table->text('intended_value')->nullable();
            $table->text('expected_name')->nullable();
            $table->string('state', 32)->nullable();
            $table->unsignedBigInteger('state_version')->nullable();
            $table->string('status', 32);
            $table->string('reason')->nullable();
            $table->text('applied_value')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('requested_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(
                ['workspace_id', 'source_record_id', 'operation', 'created_at'],
                'swop_ws_srec_op_created_index',
            );

            $table->unique(
                ['source_record_id', 'operation', 'state_version'],
                'swop_srec_op_state_ver_unique',
            );

            $table->foreign(
                ['workspace_id', 'data_source_id'],
                'swop_ws_ds_fk',
            )->references(['workspace_id', 'id'])->on('data_sources')->restrictOnDelete();

            $table->foreign(
                ['workspace_id', 'source_record_id'],
                'swop_ws_srec_fk',
            )->references(['workspace_id', 'id'])->on('source_records')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_write_operations');
    }
};
