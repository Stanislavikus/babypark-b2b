<?php

namespace App\Services\Sync;

use App\Models\ConnectorSchemaFieldClassification;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Support\Fields\MeasureUnits;
use Illuminate\Support\Collection;

/**
 * In which unit an attribute of a channel expects the number of a field: the one a person chose in the mapping (`external_unit`), else the one
 * the attribute states itself now. Only the choice is stored, so a new structure of the shop works at once and never touches a choice (CH-006).
 */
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
        return $this->unitIn($externalFieldKey, $this->label($connectorAccountId, $externalFieldKey));
    }

    /** The unit in which the number of this mapping is sent. The form, the check and the transfer all ask here. */
    public function expected(FieldMapping $mapping): ?string
    {
        return $mapping->external_unit ?? (($account = $mapping->syncConfiguration?->connector_account_id) === null
            ? null : $this->stated((string) $account, (string) $mapping->external_field_key));
    }

    /**
     * expected() for all mappings of one connection at once.
     *
     * @param  Collection<int, FieldMapping>  $mappings
     * @return array<string, ?string> id of a mapping => unit
     */
    public function expectedOf(string $connectorAccountId, Collection $mappings): array
    {
        $labels = $this->labels($connectorAccountId, $mappings->whereNull('external_unit')->pluck('external_field_key')->unique()->values()->all());

        return $mappings->mapWithKeys(fn (FieldMapping $mapping): array => [
            $mapping->id => $mapping->external_unit ?? $this->unitIn((string) $mapping->external_field_key, $labels[$mapping->external_field_key] ?? (string) $mapping->external_field_key),
        ])->all();
    }

    public function label(string $connectorAccountId, string $externalFieldKey): string
    {
        return $this->labels($connectorAccountId, [$externalFieldKey])[$externalFieldKey] ?? $externalFieldKey;
    }

    /**
     * @param  list<string>  $externalFieldKeys
     * @return array<string, string>
     */
    private function labels(string $connectorAccountId, array $externalFieldKeys): array
    {
        return $externalFieldKeys === [] ? [] : ConnectorSchemaFieldClassification::withoutWorkspaceScope()->with('latestSnapshotField')
            ->where('connector_account_id', $connectorAccountId)->whereIn('external_field_key', $externalFieldKeys)->get()
            ->filter(static fn (ConnectorSchemaFieldClassification $attribute): bool => filled($attribute->latestSnapshotField?->external_label))
            ->mapWithKeys(static fn (ConnectorSchemaFieldClassification $attribute): array => [(string) $attribute->external_field_key => (string) $attribute->latestSnapshotField->external_label])
            ->all();
    }

    private function unitIn(string $externalFieldKey, string $label): ?string
    {
        return $this->isSetByShop($externalFieldKey) ? null : MeasureUnits::fromLabels(['uk' => $label], $externalFieldKey);
    }

    /** The unit a person chose for the attribute, in any set of attributes. Null when nobody did: then the one the attribute states is used. */
    public function chosen(string $syncConfigurationId, string $fieldBindingId, string $externalFieldKey): ?string
    {
        return FieldMapping::withoutWorkspaceScope()->where('sync_configuration_id', $syncConfigurationId)
            ->where('field_binding_id', $fieldBindingId)->where('external_field_key', $externalFieldKey)->value('external_unit');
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
