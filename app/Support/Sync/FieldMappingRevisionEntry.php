<?php

namespace App\Support\Sync;

final readonly class FieldMappingRevisionEntry
{
    /**
     * @param  list<FieldOptionMappingRevisionEntry>  $optionMappings
     * @param  array{from: ?string, to: string}|null  $unitConversion
     */
    public function __construct(
        public string $fieldBindingId,
        public string $externalFieldKey,
        public array $optionMappings = [],
        public ?int $attributeSetScope = null,
        public ?array $unitConversion = null,
    ) {}

    /**
     * @return array{
     *     field_binding_id: string,
     *     external_field_key: string,
     *     attribute_set_scope: ?int,
     *     option_mappings: list<array{internal_option_key: string, external_option_value: string}>,
     *     unit_conversion?: array{from: ?string, to: string}
     * }
     */
    public function toRevisionArray(): array
    {
        return [
            'field_binding_id' => $this->fieldBindingId,
            'external_field_key' => $this->externalFieldKey,
            'attribute_set_scope' => $this->attributeSetScope,
            'option_mappings' => array_map(
                static fn (FieldOptionMappingRevisionEntry $entry): array => $entry->toRevisionArray(),
                $this->optionMappings,
            ),
            // Only when there is one, so mappings without it keep their revision.
            ...($this->unitConversion === null ? [] : ['unit_conversion' => $this->unitConversion]),
        ];
    }
}
