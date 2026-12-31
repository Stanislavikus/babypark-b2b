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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Saves the whole card of a field at once, so the unit of the catalogue and the units of the channels always agree and nobody undoes what another has saved. */
final class FieldCardService
{
    private const DISPLAY = ['is_required', 'is_filterable', 'is_sortable', 'sort_order'];

    public function __construct(
        private readonly FieldDefinitionGovernance $governance,
        private readonly FieldDefinitionMutationService $fields,
        private readonly ChannelUnitService $channels,
        private readonly FieldMappingAuthorizationService $mappings,
        private readonly SyncConfigurationMutationCoordinator $configurations,
    ) {}

    /**
     * Everything a person may change in the card, one line for each value: «label», «unit», «channels.{row}», «bindings.product.is_required».
     *
     * @return array<string, mixed>
     */
    public function read(FieldDefinition $definition, string $workspaceId): array
    {
        return $this->values($definition, $this->channels->of($definition, $workspaceId));
    }

    /**
     * Saves only what this person has changed since the card was opened. What somebody else has saved meanwhile stays; when both have
     * changed the same value, the person decides.
     *
     * @param  array<string, mixed>  $typed  the values of read() as they are on the screen; values left out are not changed
     * @param  array<string, mixed>  $seen  the same values as the card has shown them
     *
     * @throws FieldCardChangedException
     */
    public function save(User $actor, Workspace $workspace, FieldDefinition $definition, array $typed, array $seen, bool $isUnitConfirmed = false): FieldDefinition
    {
        return DB::transaction(function () use ($actor, $workspace, $definition, $typed, $seen, $isUnitConfirmed): FieldDefinition {
            // Before anything else is read, so that all of it is what is saved now.
            $definition = FieldDefinition::withoutWorkspaceScope()->whereKey($definition->id)->lockForUpdate()->firstOrFail();
            $rows = $this->channels->of($definition, (string) $workspace->id);
            $now = $this->values($definition, $rows);
            $changes = array_filter(array_intersect_key($typed, $now, $seen), static fn (mixed $value, string $name): bool => ! self::isSame($value, $seen[$name]), ARRAY_FILTER_USE_BOTH);
            $changedByOthers = array_filter($changes, static fn (mixed $value, string $name): bool => ! self::isSame($now[$name], $seen[$name]) && ! self::isSame($now[$name], $value), ARRAY_FILTER_USE_BOTH);
            if ($changedByOthers !== []) {
                throw new FieldCardChangedException(array_intersect_key($now, $changedByOthers));
            }
            $before = $definition->measureUnit();
            if ($this->governance->canEdit($actor, $workspace, $definition)) {
                if (array_intersect_key($changes, array_flip(['label', 'unit', 'tolerance_percent', 'is_safety', 'other_measures'])) !== []) {
                    $final = [...$now, ...$changes];
                    $definition = $this->fields->setMeasure(
                        $actor, $workspace, $definition,
                        filled($final['unit']) ? (string) $final['unit'] : null,
                        (float) $final['tolerance_percent'], (bool) $final['is_safety'], $isUnitConfirmed,
                        array_values((array) $final['other_measures']), (string) $final['label'],
                    );
                }
                $this->present($definition, $changes);
            }
            $this->setUnitsOfChannels($actor, $workspace, $definition, $rows, $changes, $before);

            return $definition->refresh();
        });
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $changes
     */
    private function setUnitsOfChannels(User $actor, Workspace $workspace, FieldDefinition $definition, Collection $rows, array $changes, ?string $before): void
    {
        $unit = $definition->measureUnit();
        foreach ($rows as $id => $row) {
            $isChanged = array_key_exists("channels.{$id}", $changes) && ! $row['fixed'];
            $chosen = $isChanged ? ($changes["channels.{$id}"] ?: null) : $row['unit'];
            $expected = $chosen ?? ($isChanged ? $row['stated'] : null);
            if (($isChanged || $unit !== $before) && $unit !== null && $expected !== null && ! MeasureUnits::isConvertible($unit, $expected)) {
                throw ValidationException::withMessages(["channels.{$id}" => __('field_card.channel_mismatch', ['channel' => $row['channel'], 'unit' => MeasureUnits::symbol($expected, app()->getLocale())])]);
            }
            if ($isChanged) {
                $this->mappings->setExternalUnit($actor, (string) $workspace->id, $row['account'], $row['configuration'], $row['binding'], $row['key'], $chosen);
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
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function values(FieldDefinition $definition, Collection $rows): array
    {
        $bindings = $definition->fieldBindings()->withoutGlobalScopes()->get();
        $visibility = $bindings->first()?->visibility_settings ?? [];
        $values = [
            'label' => $definition->localizedLabel(),
            'unit' => $definition->unit,
            'tolerance_percent' => (float) $definition->tolerance_percent,
            'is_safety' => (bool) $definition->is_safety,
            'other_measures' => array_values($definition->other_measures ?? []),
            'visibility.admin' => (bool) ($visibility['admin'] ?? false),
            'visibility.b2b' => (bool) ($visibility['b2b'] ?? false),
        ];
        foreach ($rows as $id => $row) {
            $values["channels.{$id}"] = $row['unit'];
        }
        foreach ($bindings as $binding) {
            foreach (self::DISPLAY as $name) {
                $values["bindings.{$binding->object_type->value}.{$name}"] = $binding->{$name};
            }
        }

        return $values;
    }

    /** @param array<string, mixed> $changes */
    private function present(FieldDefinition $definition, array $changes): void
    {
        foreach (FieldBinding::withoutWorkspaceScope()->where('field_definition_id', $definition->id)->lockForUpdate()->get() as $binding) {
            $visibility = $binding->visibility_settings ?? [];
            foreach (['admin', 'b2b'] as $place) {
                if (array_key_exists("visibility.{$place}", $changes)) {
                    $visibility[$place] = (bool) $changes["visibility.{$place}"];
                }
            }
            $binding->visibility_settings = $visibility;
            foreach (self::DISPLAY as $name) {
                if (array_key_exists($key = "bindings.{$binding->object_type->value}.{$name}", $changes)) {
                    $binding->{$name} = $changes[$key];
                }
            }
            $binding->save();
        }
    }

    /** A form gives «0» for 0 and an empty text for nothing. */
    private static function isSame(mixed $one, mixed $other): bool
    {
        $plain = static fn (mixed $value): mixed => match (true) {
            $value === '', $value === [] => null,
            is_numeric($value) => (float) $value,
            default => $value,
        };

        return $plain($one) === $plain($other);
    }
}
