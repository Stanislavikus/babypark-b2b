<?php

namespace App\Services\Sync;

use App\Enums\AttributeDataType;
use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Services\Connectors\AuthoritativeExternalOptionChoiceResolver;

final class FieldOptionMappingEligibilityResolver
{
    public function __construct(
        private readonly FieldDefinitionOptionCatalog $optionCatalog,
        private readonly AuthoritativeExternalOptionChoiceResolver $externalOptionChoiceResolver,
    ) {}

    public function isEligibleMapping(FieldMapping $mapping): bool
    {
        $mapping->loadMissing('fieldBinding.fieldDefinition');

        $binding = $mapping->fieldBinding;
        $definition = $binding?->fieldDefinition;

        if ($binding === null || $definition === null) {
            return false;
        }

        if ($this->optionCatalog->isBrandBinding($binding)) {
            return $this->isEligibleBrandMapping($mapping, $binding, $definition);
        }

        return $this->isEligibleBindingAndDefinition($binding, $definition);
    }

    /** Brand needs option mapping only when the channel field is itself a list of options. */
    private function isEligibleBrandMapping(FieldMapping $mapping, FieldBinding $binding, FieldDefinition $definition): bool
    {
        if ($binding->status !== AttributeStatus::Active || $definition->status !== AttributeStatus::Active) {
            return false;
        }

        $mapping->loadMissing('syncConfiguration.connectorAccount');
        $account = $mapping->syncConfiguration?->connectorAccount;

        return $account !== null
            && $this->externalOptionChoiceResolver->resolveChoices($account, (string) $mapping->external_field_key) !== [];
    }

    public function isEligibleBinding(FieldBinding $binding): bool
    {
        $binding->loadMissing('fieldDefinition');

        $definition = $binding->fieldDefinition;

        if ($definition === null) {
            return false;
        }

        return $this->isEligibleBindingAndDefinition($binding, $definition);
    }

    private function isEligibleBindingAndDefinition(FieldBinding $binding, FieldDefinition $definition): bool
    {
        if ($binding->status !== AttributeStatus::Active) {
            return false;
        }

        if ($definition->status !== AttributeStatus::Active) {
            return false;
        }

        if (! in_array($binding->object_type, [FieldObjectType::Product, FieldObjectType::ProductVariant], true)) {
            return false;
        }

        if ($definition->data_type !== AttributeDataType::Select) {
            return false;
        }

        if ($definition->is_multi_value) {
            return false;
        }

        return $this->optionCatalog->currentOptionCodes($definition) !== [];
    }
}
