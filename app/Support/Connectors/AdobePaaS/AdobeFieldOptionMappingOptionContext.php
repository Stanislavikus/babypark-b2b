<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\FieldOptionMappingReadModel\ExternalOptionChoice;

final class AdobeFieldOptionMappingOptionContext
{
    public function __construct(
        private readonly AdobeProductExportMetadataReader $metadataReader,
    ) {}

    public function resolveProviderAttributeSetId(FieldMapping $mapping): ?int
    {
        $mapping->loadMissing('adobeProductAttributeSet', 'syncConfiguration');

        if ($mapping->adobe_product_attribute_set_id !== null) {
            return $mapping->adobeProductAttributeSet?->provider_attribute_set_id;
        }

        $configuration = $mapping->syncConfiguration;

        if ($configuration === null) {
            return null;
        }

        return AdobeProductExportExecutionConfiguration::fromPayload(
            $configuration->connectorExecutionConfiguration()->payload(),
        )->attributeSetId;
    }

    public function metadataForMapping(ConnectorAccount $account, FieldMapping $mapping): AdobeProductExportExecutionMetadata
    {
        return $this->metadataReader->read(
            $account->workspace_id,
            $account->id,
            $this->resolveProviderAttributeSetId($mapping),
        );
    }

    public function attributeSetName(AdobeProductExportExecutionMetadata $metadata): string
    {
        foreach ($metadata->attributeSets as $attributeSet) {
            if (($attributeSet['attribute_set_id'] ?? null) === $metadata->selectedAttributeSetId) {
                return (string) ($attributeSet['attribute_set_name'] ?? '');
            }
        }

        return '';
    }

    /**
     * @return list<ExternalOptionChoice>
     */
    public function choicesForField(AdobeProductExportExecutionMetadata $metadata, string $externalFieldKey): array
    {
        $attribute = $metadata->attributeByCode($externalFieldKey);

        if ($attribute === null) {
            return [];
        }

        $choices = [];

        foreach ($attribute->options as $value => $label) {
            $choices[] = new ExternalOptionChoice(
                value: (string) $value,
                label: (string) $label,
            );
        }

        usort(
            $choices,
            static fn (ExternalOptionChoice $left, ExternalOptionChoice $right): int => strcmp(
                $left->presentationLabel(),
                $right->presentationLabel(),
            ),
        );

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    public function searchChoices(
        AdobeProductExportExecutionMetadata $metadata,
        string $externalFieldKey,
        string $search = '',
    ): array {
        $needle = mb_strtolower(trim($search));
        $options = [];

        foreach ($this->choicesForField($metadata, $externalFieldKey) as $choice) {
            if ($needle !== ''
                && ! str_contains(mb_strtolower($choice->presentationLabel()), $needle)
                && ! str_contains(mb_strtolower($choice->value), $needle)) {
                continue;
            }

            $options[$choice->value] = $choice->presentationLabel();
        }

        return $options;
    }

    public function labelForValue(
        AdobeProductExportExecutionMetadata $metadata,
        string $externalFieldKey,
        string $value,
    ): ?string {
        foreach ($this->choicesForField($metadata, $externalFieldKey) as $choice) {
            if ($choice->value === $value) {
                return $choice->presentationLabel();
            }
        }

        return null;
    }

    /**
     * @throws FieldMappingValidationException
     */
    public function assertExternalOptionAllowed(
        AdobeProductExportExecutionMetadata $metadata,
        string $externalFieldKey,
        string $externalOptionValue,
    ): void {
        if ($externalFieldKey === '') {
            return;
        }

        $attribute = $metadata->attributeByCode($externalFieldKey);
        $attributeSetName = $this->attributeSetName($metadata);

        if ($attribute === null) {
            throw FieldMappingValidationException::invalidExternalOptionValue(
                $externalOptionValue,
                $externalFieldKey,
                presentationValue: $externalOptionValue,
                attributeSetName: $attributeSetName,
            );
        }

        if (! array_key_exists($externalOptionValue, $attribute->options)) {
            $presentationValue = $externalOptionValue;

            if (ctype_digit($externalOptionValue)) {
                $presentationValue = $attribute->defaultFrontendLabel ?? $externalFieldKey;
            }

            throw FieldMappingValidationException::invalidExternalOptionValue(
                $externalOptionValue,
                $externalFieldKey,
                presentationValue: $presentationValue,
                attributeSetName: $attributeSetName,
            );
        }
    }
}
