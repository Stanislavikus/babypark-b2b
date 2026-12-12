<?php

namespace App\Support\Sync\Exceptions;

use RuntimeException;

final class FieldMappingConflictException extends RuntimeException
{
    public static function internalTargetAlreadyMapped(string $fieldBindingId, ?\Throwable $previous = null): self
    {
        return new self(
            "Field binding {$fieldBindingId} is already mapped in this sync configuration.",
            previous: $previous,
        );
    }

    public static function externalFieldAlreadyMapped(string $externalFieldKey, ?\Throwable $previous = null): self
    {
        return new self(
            "External field key {$externalFieldKey} is already mapped in this sync configuration.",
            previous: $previous,
        );
    }

    public static function duplicateGlobalMapping(string $fieldBindingId, string $externalFieldKey): self
    {
        return new self(
            "Set-scoped mapping duplicates an existing global mapping for binding {$fieldBindingId} to {$externalFieldKey}.",
        );
    }

    public static function effectiveExternalKeyConflict(string $externalFieldKey, ?\Throwable $previous = null): self
    {
        return new self(
            "External field key {$externalFieldKey} would conflict with another binding in the effective mapping set.",
            previous: $previous,
        );
    }
}
