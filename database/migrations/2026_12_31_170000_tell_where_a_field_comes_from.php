<?php

use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Services\Sync\SyncConfigurationMutationCoordinator;
use App\Support\Fields\MeasureUnits;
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
        $this->readUnitsOfAttributes();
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

    /** The unit an attribute names in its own label or code, as a new mapping reads it. */
    private function readUnitsOfAttributes(): void
    {
        $mappings = DB::table('field_mappings as mapping')
            ->join('field_bindings as binding', 'binding.id', '=', 'mapping.field_binding_id')
            ->join('field_definitions as field', 'field.id', '=', 'binding.field_definition_id')
            ->join('sync_configurations as configuration', 'configuration.id', '=', 'mapping.sync_configuration_id')
            ->leftJoin('connector_schema_field_classifications as attribute', function ($join): void {
                $join->on('attribute.connector_account_id', '=', 'configuration.connector_account_id')
                    ->on('attribute.external_field_key', '=', 'mapping.external_field_key');
            })
            ->leftJoin('connector_schema_snapshot_fields as snapshot', 'snapshot.id', '=', 'attribute.latest_snapshot_field_id')
            ->whereIn('field.data_type', ['number', 'decimal'])
            ->get(['mapping.id', 'mapping.external_field_key', 'mapping.sync_configuration_id', 'snapshot.external_label']);
        $changed = [];
        foreach ($mappings as $mapping) {
            // The unit of the shipping weight is a setting of the shop.
            $unit = $mapping->external_field_key === 'weight' ? null
                : MeasureUnits::fromLabels(['uk' => $mapping->external_label ?? $mapping->external_field_key], (string) $mapping->external_field_key);
            if ($unit !== null) {
                DB::table('field_mappings')->where('id', $mapping->id)->update(['external_unit' => $unit]);
                if (FieldMapping::withoutGlobalScopes()->with(['fieldBinding' => static fn ($query) => $query->withoutGlobalScopes(), 'fieldBinding.fieldDefinition' => static fn ($query) => $query->withoutGlobalScopes()])->find($mapping->id)?->unitConversion() !== null) {
                    $changed[$mapping->sync_configuration_id] = true;
                }
            }
        }
        // Numbers of these configurations are converted from now on, so a check made before is no longer valid.
        SyncConfiguration::withoutGlobalScopes()->whereKey(array_keys($changed))->get()
            ->each(fn (SyncConfiguration $configuration) => app(SyncConfigurationMutationCoordinator::class)->refreshConfigurationRevision($configuration));
    }
};
