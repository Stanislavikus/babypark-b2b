<?php

namespace App\Services\Fields;

use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\ChannelUnitService;
use App\Services\Sync\FieldMappingAuthorizationService;
use App\Services\Sync\SyncConfigurationMutationCoordinator;
use App\Support\Fields\FieldDefinitionGovernance;
use App\Support\Fields\MeasureUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Saves the whole card of a field at once, so the unit of the catalogue and the units of the channels always agree. */
final class FieldCardService
{
    public function __construct(
        private readonly FieldDefinitionGovernance $governance,
        private readonly FieldDefinitionMutationService $fields,
        private readonly ChannelUnitService $channels,
        private readonly FieldMappingAuthorizationService $mappings,
        private readonly SyncConfigurationMutationCoordinator $configurations,
    ) {}

    /**
     * @param  array<string, mixed>  $data  label, unit, tolerance_percent, is_safety, other_measures, unit_confirmed, visibility, bindings
     * @param  array<string, string|null>  $units  row of ChannelUnitService::of() => unit; rows left out stay as they are
     */
    public function save(User $actor, Workspace $workspace, FieldDefinition $definition, array $data, array $units): FieldDefinition
    {
        return DB::transaction(function () use ($actor, $workspace, $definition, $data, $units): FieldDefinition {
            $before = $definition->measureUnit();
            if ($this->governance->canEdit($actor, $workspace, $definition)) {
                $definition = $this->fields->setMeasure(
                    $actor, $workspace, $definition,
                    filled($data['unit'] ?? null) ? (string) $data['unit'] : null,
                    (float) ($data['tolerance_percent'] ?? 0),
                    (bool) ($data['is_safety'] ?? false),
                    (bool) ($data['unit_confirmed'] ?? false),
                    array_values((array) ($data['other_measures'] ?? [])),
                    isset($data['label']) ? (string) $data['label'] : null,
                );
                $this->present($definition, $data);
            }
            $rows = $this->channels->of($definition, (string) $workspace->id);
            foreach (array_intersect_key($units, $rows->all()) as $id => $unit) {
                $row = $rows[$id];
                if ($row['unit'] !== $unit && ! $row['fixed']) {
                    $this->mappings->setExternalUnit($actor, (string) $workspace->id, $row['account'], $row['configuration'], $row['binding'], $row['key'], $unit);
                    $rows[$id] = [...$row, 'unit' => $unit];
                }
            }
            $unit = $definition->measureUnit();
            foreach ($rows as $id => $row) {
                if ($unit !== null && $row['unit'] !== null && MeasureUnits::family($row['unit']) !== MeasureUnits::family($unit)) {
                    throw ValidationException::withMessages(["channels.{$id}" => __('field_card.channel_mismatch', ['channel' => $row['channel'], 'unit' => MeasureUnits::symbol($row['unit'], app()->getLocale())])]);
                }
            }
            if ($unit !== $before) {
                // What was checked for a transfer was checked with the old unit, in every shop when the field is shared.
                SyncConfiguration::withoutWorkspaceScope()
                    ->whereIn('id', FieldMapping::withoutWorkspaceScope()->select('sync_configuration_id')
                        ->whereIn('field_binding_id', FieldBinding::withoutWorkspaceScope()->select('id')->where('field_definition_id', $definition->id)))
                    ->orderBy('id')->lockForUpdate()->get()
                    ->each(fn (SyncConfiguration $configuration) => $this->configurations->refreshConfigurationRevision($configuration));
            }

            return $definition->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    private function present(FieldDefinition $definition, array $data): void
    {
        foreach (FieldBinding::withoutWorkspaceScope()->where('field_definition_id', $definition->id)->get() as $binding) {
            $values = (array) ($data['bindings'][$binding->object_type->value] ?? []);
            $binding->fill(array_intersect_key($values, array_flip(['is_required', 'is_filterable', 'is_sortable', 'sort_order'])));
            if (isset($data['visibility'])) {
                $binding->visibility_settings = [...$binding->visibility_settings ?? [], ...array_map(boolval(...), array_intersect_key($data['visibility'], ['admin' => 1, 'b2b' => 1]))];
            }
            $binding->save();
        }
    }
}
