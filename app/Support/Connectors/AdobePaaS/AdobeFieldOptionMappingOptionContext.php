<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\FieldOptionMappingReadModel\ExternalOptionChoice;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class AdobeFieldOptionMappingOptionContext
{
    /** @var array<string, array<string, mixed>> */
    private static array $requestCatalogMemo = [];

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
        $fieldKey = (string) $mapping->external_field_key;
        $payload = $this->cachedCatalogPayload($account, $mapping, $fieldKey);

        return $this->metadataFromPayload($payload, $fieldKey);
    }

    public function catalogForMapping(ConnectorAccount $account, FieldMapping $mapping): ?AdobeFieldOptionMappingOptionCatalog
    {
        try {
            $fieldKey = (string) $mapping->external_field_key;
            $payload = $this->cachedCatalogPayload($account, $mapping, $fieldKey);

            return $this->catalogFromPayload($payload);
        } catch (Throwable) {
            return null;
        }
    }

    public function invalidateCachedCatalogsForAccount(string $workspaceId, string $accountId): void
    {
        $versionKey = $this->cacheVersionKey($workspaceId, $accountId);

        if (Cache::has($versionKey)) {
            Cache::increment($versionKey);
        } else {
            Cache::put($versionKey, 1, now()->addDay());
        }

        foreach (array_keys(self::$requestCatalogMemo) as $memoKey) {
            if (str_starts_with($memoKey, "{$workspaceId}:{$accountId}:")) {
                unset(self::$requestCatalogMemo[$memoKey]);
            }
        }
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

    /**
     * @return array{
     *     selected_attribute_set_id: int,
     *     attribute_set_name: string,
     *     field_present: bool,
     *     options: array<string, string>,
     *     default_frontend_label: ?string,
     * }
     */
    private function fetchCatalogPayload(ConnectorAccount $account, FieldMapping $mapping, string $fieldKey): array
    {
        $setId = $this->resolveProviderAttributeSetId($mapping);
        $metadata = $this->metadataReader->read(
            $account->workspace_id,
            $account->id,
            $setId,
            $fieldKey !== '' ? [$fieldKey] : [],
        );
        $attribute = $metadata->attributeByCode($fieldKey);

        return [
            'selected_attribute_set_id' => $metadata->selectedAttributeSetId,
            'attribute_set_name' => $this->attributeSetName($metadata),
            'field_present' => $attribute !== null,
            'options' => $attribute?->options ?? [],
            'default_frontend_label' => $attribute?->defaultFrontendLabel,
        ];
    }

    /**
     * @return array{
     *     selected_attribute_set_id: int,
     *     attribute_set_name: string,
     *     field_present: bool,
     *     options: array<string, string>,
     *     default_frontend_label: ?string,
     * }
     */
    private function cachedCatalogPayload(ConnectorAccount $account, FieldMapping $mapping, string $fieldKey): array
    {
        $workspaceId = $account->workspace_id;
        $accountId = $account->id;
        $setId = $this->resolveProviderAttributeSetId($mapping);
        $memoKey = "{$workspaceId}:{$accountId}:{$setId}:{$fieldKey}";

        if (isset(self::$requestCatalogMemo[$memoKey])) {
            return self::$requestCatalogMemo[$memoKey];
        }

        $cacheKey = $this->catalogCacheKey($workspaceId, $accountId, $setId, $fieldKey);

        /** @var array<string, mixed> $payload */
        $payload = Cache::remember($cacheKey, 120, fn (): array => $this->fetchCatalogPayload($account, $mapping, $fieldKey));

        self::$requestCatalogMemo[$memoKey] = $payload;

        return $payload;
    }

    private function cacheVersionKey(string $workspaceId, string $accountId): string
    {
        return "adobe_field_option_mapping_catalog_version:{$workspaceId}:{$accountId}";
    }

    private function catalogCacheKey(
        string $workspaceId,
        string $accountId,
        ?int $setId,
        string $fieldKey,
    ): string {
        $version = (int) Cache::get($this->cacheVersionKey($workspaceId, $accountId), 0);

        return "adobe_field_option_mapping_catalog:{$workspaceId}:{$accountId}:{$version}:{$setId}:{$fieldKey}";
    }

    /**
     * @param  array{
     *     selected_attribute_set_id: int,
     *     attribute_set_name: string,
     *     field_present: bool,
     *     options: array<string, string>,
     *     default_frontend_label: ?string,
     * }  $payload
     */
    private function catalogFromPayload(array $payload): AdobeFieldOptionMappingOptionCatalog
    {
        $choices = [];
        $labelsByValue = [];

        foreach ($payload['options'] as $value => $label) {
            $choice = new ExternalOptionChoice(value: (string) $value, label: (string) $label);
            $choices[] = $choice;
            $labelsByValue[$choice->value] = $choice->presentationLabel();
        }

        usort(
            $choices,
            static fn (ExternalOptionChoice $left, ExternalOptionChoice $right): int => strcmp(
                $left->presentationLabel(),
                $right->presentationLabel(),
            ),
        );

        return new AdobeFieldOptionMappingOptionCatalog(
            choices: $choices,
            labelsByValue: $labelsByValue,
            fieldPresent: (bool) $payload['field_present'],
        );
    }

    /**
     * @param  array{
     *     selected_attribute_set_id: int,
     *     attribute_set_name: string,
     *     field_present: bool,
     *     options: array<string, string>,
     *     default_frontend_label: ?string,
     * }  $payload
     */
    private function metadataFromPayload(array $payload, string $fieldKey): AdobeProductExportExecutionMetadata
    {
        $attributes = [];

        if ($payload['field_present']) {
            $attributes[$fieldKey] = new AdobeAttributeMetadata(
                attributeId: 0,
                code: $fieldKey,
                frontendInput: 'select',
                scope: 'global',
                options: $payload['options'],
                defaultFrontendLabel: $payload['default_frontend_label'],
            );
        }

        $setId = (int) $payload['selected_attribute_set_id'];

        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: $setId,
            attributeSets: [['attribute_set_id' => $setId, 'attribute_set_name' => $payload['attribute_set_name']]],
            attributes: $attributes,
        );
    }
}
