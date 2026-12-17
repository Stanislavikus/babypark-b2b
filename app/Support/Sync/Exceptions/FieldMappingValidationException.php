<?php

namespace App\Support\Sync\Exceptions;

use RuntimeException;

final class FieldMappingValidationException extends RuntimeException
{
    private ?string $invalidExternalOptionPresentation = null;

    private ?string $invalidExternalFieldKey = null;

    private ?string $invalidExternalAttributeSetName = null;

    public static function nonProductsConfiguration(string $syncConfigurationId): self
    {
        return new self(
            "Sync configuration {$syncConfigurationId} is not a products configuration.",
        );
    }

    public static function foreignWorkspaceBinding(string $fieldBindingId): self
    {
        return new self(
            "Field binding {$fieldBindingId} is not eligible for this workspace.",
        );
    }

    public static function foreignWorkspaceDefinition(string $fieldDefinitionId): self
    {
        return new self(
            "Field definition {$fieldDefinitionId} is not eligible for this workspace.",
        );
    }

    public static function archivedBinding(string $fieldBindingId): self
    {
        return new self(
            "Field binding {$fieldBindingId} is archived.",
        );
    }

    public static function archivedDefinition(string $fieldDefinitionId): self
    {
        return new self(
            "Field definition {$fieldDefinitionId} is archived.",
        );
    }

    public static function customerObjectType(string $fieldBindingId): self
    {
        return new self(
            "Field binding {$fieldBindingId} is not a product or product variant target.",
        );
    }

    public static function mappingNotFound(string $syncConfigurationId, string $identifier): self
    {
        return new self(
            "No field mapping identified by {$identifier} exists in sync configuration {$syncConfigurationId}.",
        );
    }

    public static function invalidInternalOptionKey(string $internalOptionKey, string $fieldDefinitionId): self
    {
        return new self(
            "Internal option '{$internalOptionKey}' is not allowed for field definition {$fieldDefinitionId}.",
        );
    }

    public static function invalidExternalOptionValue(
        string $externalOptionValue,
        string $externalFieldKey,
        ?string $presentationValue = null,
        ?string $attributeSetName = null,
    ): self {
        $exception = new self(
            "External option '{$externalOptionValue}' is not valid for external field '{$externalFieldKey}'.",
        );
        $exception->invalidExternalOptionPresentation = $presentationValue ?? $externalOptionValue;
        $exception->invalidExternalFieldKey = $externalFieldKey;
        $exception->invalidExternalAttributeSetName = $attributeSetName;

        return $exception;
    }

    public function hasInvalidExternalOptionContext(): bool
    {
        return $this->invalidExternalFieldKey !== null;
    }

    public function invalidExternalOptionPresentation(): string
    {
        return $this->invalidExternalOptionPresentation ?? '';
    }

    public function invalidExternalFieldKey(): string
    {
        return $this->invalidExternalFieldKey ?? '';
    }

    public function invalidExternalAttributeSetName(): string
    {
        return $this->invalidExternalAttributeSetName ?? '';
    }

    public static function globalScopeOnlyExternalKey(string $externalFieldKey): self
    {
        return new self(
            "External field key {$externalFieldKey} may only be mapped at global scope.",
        );
    }

    public static function attributeSetNotEligible(string $attributeSetId): self
    {
        return new self(
            "Attribute set {$attributeSetId} is not eligible for this connector configuration.",
        );
    }

    public static function attributeSetLocked(string $attributeSetId): self
    {
        return new self(
            "Attribute set {$attributeSetId} is no longer active in catalogue structure.",
        );
    }

    public static function externalKeyNotMemberOfAttributeSet(string $externalFieldKey, string $attributeSetId): self
    {
        return new self(
            "External field key {$externalFieldKey} is not a current member of attribute set {$attributeSetId}.",
        );
    }

    public static function invalidBatchAction(): self
    {
        return new self('Invalid field mapping batch action.');
    }
}
