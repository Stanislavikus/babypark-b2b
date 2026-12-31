<?php

use App\Models\SyncConfiguration;
use App\Services\Sync\SyncConfigurationMutationCoordinator;
use App\Support\Sync\FieldMappingRevisionEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** How a field of a company appeared, and in which unit an attribute of a channel expects its number. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_definitions', function (Blueprint $table): void {
            $table->string('created_via', 20)->nullable()->after('scope');
            $table->foreignUuid('created_by_connector_account_id')->nullable()->after('created_via')->constrained('connector_accounts')->nullOnDelete();
        });
        Schema::table('field_mappings', function (Blueprint $table): void {
            $table->string('external_unit', 40)->nullable()->after('external_field_key');
        });
        $this->tellOriginOfFields();
        $this->checkConvertedNumbersAgain();
    }

    public function down(): void
    {
        Schema::table('field_mappings', function (Blueprint $table): void {
            $table->dropColumn('external_unit');
        });
        Schema::table('field_definitions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by_connector_account_id');
            $table->dropColumn('created_via');
        });
    }

    /** Only what is proven: a link kept by the platform, or the code «mg_…», which a person cannot give to a field. */
    private function tellOriginOfFields(): void
    {
        DB::table('adobe_product_attribute_materializations')->orderBy('id')->each(function (object $row): void {
            DB::table('field_definitions')->where('id', $row->field_definition_id)->whereNull('created_via')
                ->update(['created_via' => 'connector', 'created_by_connector_account_id' => $row->connector_account_id]);
        });
        $fields = DB::table('field_definitions')->where('scope', 'workspace_custom')->whereNull('created_via')->whereRaw("substr(code, 1, 3) = 'mg_'")->get(['id', 'workspace_id', 'code']);
        foreach ($fields as $field) {
            $accounts = DB::table('adobe_product_attribute_lineages')->where('workspace_id', $field->workspace_id)
                ->where('last_external_field_key', substr($field->code, 3))->distinct()->pluck('connector_account_id');
            DB::table('field_definitions')->where('id', $field->id)
                ->update(['created_via' => 'connector', 'created_by_connector_account_id' => $accounts->count() === 1 ? $accounts->first() : null]);
        }
    }

    /** Numbers are converted from now on where an attribute states another unit than the field has, so a check made before is no longer valid. */
    private function checkConvertedNumbersAgain(): void
    {
        SyncConfiguration::withoutGlobalScopes()->whereIn('id', DB::table('field_mappings')->select('sync_configuration_id'))->get()
            ->filter(static fn (SyncConfiguration $configuration): bool => collect(app(SyncConfigurationMutationCoordinator::class)->effectiveMappingPayload($configuration))
                ->contains(static fn (FieldMappingRevisionEntry $mapping): bool => $mapping->unitConversion !== null))
            ->each(static fn (SyncConfiguration $configuration) => app(SyncConfigurationMutationCoordinator::class)->refreshConfigurationRevision($configuration));
    }
};
