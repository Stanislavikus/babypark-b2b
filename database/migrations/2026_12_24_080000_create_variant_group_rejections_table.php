<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Proposals a person has declined. The fingerprint covers what was compared, so a changed proposal is shown again. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variant_group_rejections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->char('fingerprint', 64);
            // For the note "declined before, changed since". It links nothing.
            $table->json('product_ids');
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'fingerprint'], 'vargrprej_ws_fingerprint_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variant_group_rejections');
    }
};
