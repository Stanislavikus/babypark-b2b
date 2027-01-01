<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A connection has an owner (the platform or one workspace), a ledger row has the workspace that used it and whose
 * budget it counts against. `owner_key` is never null, so the composite foreign keys keep enforcing the pair.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->assertEmpty();
        $this->dropTables();

        Schema::create('ai_platform_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('is_enabled')->default(false);
            $table->decimal('budget_total_usd', 12, 4)->nullable();
            $table->timestamps();
        });
        DB::table('ai_platform_settings')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        Schema::table('ai_workspace_settings', function (Blueprint $table): void {
            // Null: the platform has not opened its connections to this workspace.
            $table->decimal('platform_limit_usd', 12, 4)->nullable();
        });

        Schema::create('ai_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Null: owned by the platform, like platform library fields.
            $table->foreignUuid('workspace_id')->nullable()->constrained('workspaces')->restrictOnDelete();
            $table->string('owner_key', 36)->storedAs("coalesce(workspace_id, 'platform')");
            $table->string('driver', 32);
            $table->string('label', 120);
            $table->text('credentials');
            $table->boolean('is_enabled')->default(false);
            $table->decimal('balance_usd', 12, 4)->nullable();
            $table->timestamp('last_check_at')->nullable();
            $table->string('last_check_status', 32)->nullable();
            $table->timestamp('models_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_key', 'label'], 'aiconn_owner_label_unique');
            $table->unique(['owner_key', 'id'], 'aiconn_owner_id_unique');
        });

        Schema::create('ai_models', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('owner_key', 36);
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
            $table->unique(['owner_key', 'id'], 'aimodel_owner_id_unique');
            $table->foreign(['owner_key', 'ai_connection_id'], 'aimodel_owner_conn_fk')
                ->references(['owner_key', 'id'])->on('ai_connections')->restrictOnDelete();
        });

        Schema::create('ai_usage_ledger', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->string('connection_owner_key', 36);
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
            $table->foreign(['connection_owner_key', 'ai_connection_id'], 'aiusage_owner_conn_fk')
                ->references(['owner_key', 'id'])->on('ai_connections')->restrictOnDelete();
            $table->foreign(['connection_owner_key', 'ai_model_id'], 'aiusage_owner_model_fk')
                ->references(['owner_key', 'id'])->on('ai_models')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            // A workspace may use a platform connection or its own, never one of another workspace.
            DB::statement(<<<'SQL'
                ALTER TABLE ai_usage_ledger ADD CONSTRAINT aiusage_owner_check
                CHECK (connection_owner_key = 'platform' OR connection_owner_key = workspace_id)
                SQL);
        }
    }

    public function down(): void
    {
        $this->assertEmpty();
        $this->dropTables();
        Schema::dropIfExists('ai_platform_settings');

        $settings = DB::table('ai_workspace_settings')->get()
            ->map(static fn (object $row): array => Arr::except((array) $row, ['platform_limit_usd']))
            ->all();
        Schema::drop('ai_workspace_settings');
        (require __DIR__.'/2026_12_22_200000_create_ai_gateway_tables.php')->up();
        DB::table('ai_workspace_settings')->insert($settings);
    }

    private function dropTables(): void
    {
        Schema::dropIfExists('ai_usage_ledger');
        Schema::dropIfExists('ai_models');
        Schema::dropIfExists('ai_connections');
    }

    /** The tables are rebuilt, so the migration refuses to run once somebody has saved a key or spent money. */
    private function assertEmpty(): void
    {
        foreach (['ai_usage_ledger', 'ai_models', 'ai_connections'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("{$table} is not empty; move its rows before changing the owner structure.");
            }
        }
    }
};
