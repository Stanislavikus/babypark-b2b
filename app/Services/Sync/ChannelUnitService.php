<?php

namespace App\Services\Sync;

use App\Models\ConnectorSchemaFieldClassification;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Support\Fields\MeasureUnits;
use Illuminate\Support\Collection;

/** In which unit an attribute of a channel expects the number of a field. The unit belongs to a mapping (CH-006). */
final class ChannelUnitService
{
    /** The unit of the shipping weight is a setting of the shop itself and is checked before a transfer. */
    private const SET_BY_SHOP = ['weight'];

    /** Such an attribute gets no unit in a mapping, whoever asks for it. */
    public function isSetByShop(string $externalFieldKey): bool
    {
        return in_array($externalFieldKey, self::SET_BY_SHOP, true);
    }

    /** The unit the attribute states in its own label or code. Null when it says nothing. */
    public function stated(string $connectorAccountId, string $externalFieldKey): ?string
    {
        return $this->isSetByShop($externalFieldKey)
            ? null
            : MeasureUnits::fromLabels(['uk' => $this->label($connectorAccountId, $externalFieldKey)], $externalFieldKey);
    }

    public function label(string $connectorAccountId, string $externalFieldKey): string
    {
        $label = ConnectorSchemaFieldClassification::withoutWorkspaceScope()->with('latestSnapshotField')
            ->where('connector_account_id', $connectorAccountId)->where('external_field_key', $externalFieldKey)
            ->first()?->latestSnapshotField?->external_label;

        return filled($label) ? (string) $label : $externalFieldKey;
    }

    /** What a new mapping starts with: the unit chosen for the same attribute in another set, else the stated one. */
    public function initial(SyncConfiguration $configuration, string $fieldBindingId, string $externalFieldKey): ?string
    {
        $definition = FieldBinding::withoutWorkspaceScope()->with(['fieldDefinition' => static fn ($query) => $query->withoutGlobalScopes()])
            ->find($fieldBindingId)?->fieldDefinition;
        if (! $definition?->isNumeric()) {
            return null;
        }
        $sibling = FieldMapping::withoutWorkspaceScope()->where('sync_configuration_id', $configuration->id)
            ->where('field_binding_id', $fieldBindingId)->where('external_field_key', $externalFieldKey)->first();

        return $sibling === null ? $this->stated((string) $configuration->connector_account_id, $externalFieldKey) : $sibling->external_unit;
    }

    /**
     * Attributes of channels that receive the field, one row for all sets of attributes.
     *
     * @return Collection<string, array{configuration: string, account: string, channel: string, binding: string, key: string, label: string, sets: list<string>, unit: ?string, stated: ?string, fixed: bool}>
     */
    public function of(FieldDefinition $definition, string $workspaceId): Collection
    {
        return FieldMapping::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereIn('field_binding_id', FieldBinding::withoutWorkspaceScope()->where('field_definition_id', $definition->id)->select('id'))
            ->with(['syncConfiguration.connectorAccount', 'adobeProductAttributeSet'])->get()
            ->filter(static fn (FieldMapping $mapping): bool => $mapping->syncConfiguration?->connectorAccount !== null)
            ->groupBy(static fn (FieldMapping $mapping): string => md5($mapping->sync_configuration_id.'|'.$mapping->field_binding_id.'|'.$mapping->external_field_key))
            ->map(function (Collection $mappings): array {
                $mapping = $mappings->first();
                $account = $mapping->syncConfiguration->connectorAccount;

                return [
                    'configuration' => (string) $mapping->sync_configuration_id,
                    'account' => (string) $account->id,
                    'channel' => (string) $account->name,
                    'binding' => (string) $mapping->field_binding_id,
                    'key' => (string) $mapping->external_field_key,
                    'label' => $this->label((string) $account->id, (string) $mapping->external_field_key),
                    'sets' => $mappings->map(static fn (FieldMapping $row): ?string => $row->adobeProductAttributeSet?->name)->filter()->unique()->sort()->values()->all(),
                    'unit' => $mapping->external_unit,
                    'stated' => $this->stated((string) $account->id, (string) $mapping->external_field_key),
                    'fixed' => $this->isSetByShop((string) $mapping->external_field_key),
                ];
            })
            ->sortBy(['channel', 'label']);
    }
}
