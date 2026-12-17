<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Services\Sync\FieldDefinitionInternalOptionValidator;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\FieldOptionMappingOptionValidator;

final class AdobeFieldOptionMappingOptionValidator implements FieldOptionMappingOptionValidator
{
    public function __construct(
        private readonly FieldDefinitionInternalOptionValidator $internalOptionValidator,
        private readonly AdobeFieldOptionMappingOptionContext $optionContext,
    ) {}

    public function validate(
        ConnectorAccount $account,
        FieldMapping $mapping,
        string $internalOptionKey,
        string $externalOptionValue,
    ): void {
        $this->internalOptionValidator->validate($mapping, $internalOptionKey);

        $mapping->loadMissing('syncConfiguration');

        if ($mapping->syncConfiguration === null) {
            throw FieldMappingValidationException::mappingNotFound('', $mapping->id);
        }

        $metadata = $this->optionContext->metadataForMapping($account, $mapping);
        $externalFieldKey = (string) $mapping->external_field_key;

        $this->optionContext->assertExternalOptionAllowed(
            $metadata,
            $externalFieldKey,
            $externalOptionValue,
        );
    }
}
