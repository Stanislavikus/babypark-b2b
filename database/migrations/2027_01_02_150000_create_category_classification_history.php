<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Permanent ids of categories and every change of the category of a product, with its author and ground. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->uuid('public_id')->nullable()->unique()->after('id');
            $table->timestamp('archived_at')->nullable();
        });

        Schema::create('category_catalogues', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('tree_version')->default(0);
            $table->timestamps();
        });

        Schema::create('category_node_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->index();
            // A category with a history is archived, the database does not let it be erased.
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->unsignedInteger('tree_version');
            $table->uuid('public_id');
            $table->uuid('parent_public_id')->nullable();
            $table->string('name');
            $table->boolean('is_active');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at');
            $table->unique(['category_id', 'tree_version'], 'category_node_versions_node_version');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('category_version')->default(0)->after('category_confirmed');
        });

        Schema::create('product_category_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->index();
            // No foreign key: the history outlives the card.
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('version');
            $table->string('operation', 16);
            $table->foreignId('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->uuid('category_public_id')->nullable();
            $table->unsignedInteger('tree_version');
            $table->string('source', 16);
            $table->string('state', 16);
            $table->uuid('decision_id')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->string('actor_ref', 128)->nullable();
            $table->string('origin_actor_ref', 128)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->uuid('rule_id')->nullable();
            $table->unsignedInteger('rule_version')->nullable();
            $table->string('cause', 32);
            $table->timestamp('created_at');
            $table->unique(['product_id', 'version'], 'product_category_versions_version');
        });

        Schema::create('category_rule_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('rule_key', 80);
            $table->uuid('rule_id');
            $table->unsignedInteger('version');
            $table->json('basis');
            $table->char('fingerprint', 64);
            $table->timestamp('created_at');
            $table->unique(['workspace_id', 'rule_key', 'version'], 'category_rule_versions_version');
        });

        DB::transaction(fn () => $this->startHistory());
    }

    /** What exists today becomes version 1. Nobody knows who chose it, so it is neither confirmed nor ascribed to anybody. */
    private function startHistory(): void
    {
        $now = now();
        foreach (DB::table('categories')->pluck('id') as $id) {
            DB::table('categories')->where('id', $id)->update(['public_id' => (string) Str::uuid()]);
        }
        foreach (DB::table('categories')->distinct()->pluck('workspace_id') as $workspaceId) {
            DB::table('category_catalogues')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $workspaceId, 'tree_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $nodes = DB::table('categories')->where('workspace_id', $workspaceId)->get(['id', 'public_id', 'parent_id', 'name', 'is_active'])->keyBy('id');
            foreach ($nodes as $node) {
                DB::table('category_node_versions')->insert(['workspace_id' => $workspaceId, 'category_id' => $node->id, 'tree_version' => 1, 'public_id' => $node->public_id,
                    'parent_public_id' => $nodes->get($node->parent_id)?->public_id, 'name' => $node->name, 'is_active' => $node->is_active, 'created_at' => $now]);
            }
        }
        DB::table('product_category_versions')->insertUsing(
            ['workspace_id', 'product_id', 'version', 'operation', 'category_id', 'category_public_id', 'tree_version', 'source', 'state', 'cause', 'created_at'],
            DB::table('products')->join('categories', 'categories.id', '=', 'products.category_id')->selectRaw(
                "products.workspace_id, products.id, 1, 'set', categories.id, categories.public_id, 1, 'unknown', 'unverified', 'before_history', ?", [$now->toDateTimeString()],
            ),
        );
        DB::table('products')->whereNotNull('category_id')->update(['category_version' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('category_rule_versions');
        Schema::dropIfExists('product_category_versions');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('category_version'));
        Schema::dropIfExists('category_node_versions');
        Schema::dropIfExists('category_catalogues');
        Schema::table('categories', function (Blueprint $table): void {
            $table->dropUnique(['public_id']);
            $table->dropColumn(['public_id', 'archived_at']);
        });
    }
};
