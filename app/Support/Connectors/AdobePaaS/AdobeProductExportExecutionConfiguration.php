<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Support\Sync\Exceptions\ConnectorExecutionConfigurationValidationException;

final readonly class AdobeProductExportExecutionConfiguration
{
    /** @param array<string, string> $storeViewLocales content language by store view code; empty = only the main store view gets texts */
    public function __construct(public int $attributeSetId, public array $storeViewLocales = []) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        $unknownKeys = array_diff(array_keys($payload), ['attribute_set_id', 'store_view_locales']);

        if ($unknownKeys !== []) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload(
                'Adobe product export execution configuration contains unknown keys: '.implode(', ', $unknownKeys).'.',
            );
        }

        $attributeSetId = $payload['attribute_set_id'] ?? null;

        if (! is_int($attributeSetId)) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload(
                'attribute_set_id must be an integer.',
            );
        }

        if ($attributeSetId < 1) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload(
                'attribute_set_id must be a positive integer.',
            );
        }

        return new self($attributeSetId, self::storeViewLocalesFrom($payload));
    }

    /**
     * Read apart from the set: a channel with sets by category may have no set of its own.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function storeViewLocalesFrom(array $payload): array
    {
        $storeViewLocales = $payload['store_view_locales'] ?? [];

        if (! is_array($storeViewLocales)) {
            throw ConnectorExecutionConfigurationValidationException::invalidPayload('store_view_locales must be an object.');
        }

        foreach ($storeViewLocales as $storeCode => $locale) {
            // "all" is the global scope of Magento, never a store view.
            if (! is_string($storeCode) || preg_match('/^[a-z][a-z0-9_]*$/i', $storeCode) !== 1 || $storeCode === 'all'
                || ! is_string($locale) || $locale === '') {
                throw ConnectorExecutionConfigurationValidationException::invalidPayload(
                    'store_view_locales must map store view codes to languages.',
                );
            }
        }

        return $storeViewLocales;
    }

    /**
     * @return array{attribute_set_id: int, store_view_locales?: array<string, string>}
     */
    public function toPayload(): array
    {
        // Absent when empty: channels without languages keep their revision.
        return [
            'attribute_set_id' => $this->attributeSetId,
            ...($this->storeViewLocales === [] ? [] : ['store_view_locales' => $this->storeViewLocales]),
        ];
    }
}
