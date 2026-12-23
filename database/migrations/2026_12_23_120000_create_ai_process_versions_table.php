<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings of a content process with their history. A platform version is the standard of every workspace; a workspace
 * version keeps only what the workspace changed, so later changes of the standard still reach it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_process_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Null: the platform standard, like platform library fields.
            $table->foreignUuid('workspace_id')->nullable()->constrained('workspaces')->restrictOnDelete();
            $table->string('owner_key', 36)->storedAs("coalesce(workspace_id, 'platform')");
            $table->string('process', 32);
            $table->unsignedInteger('version');
            $table->string('status', 16);
            // Null for the archive, so an owner has at most one draft and one active version.
            $table->string('slot', 16)->nullable()->storedAs("case when status in ('draft', 'active') then status end");
            $table->json('settings');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_key', 'process', 'version'], 'aiprocver_owner_version_unique');
            $table->unique(['owner_key', 'process', 'slot'], 'aiprocver_owner_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_process_versions');
    }
};
