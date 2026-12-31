<?php

namespace App\Services\Fields;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Support\Fields\FieldAssignmentLevel;

final class CreateFieldData
{
    /**
     * @param  array{uk: string, ru?: ?string, en?: ?string}  $localizedLabels
     * @param  list<string>|null  $otherMeasures
     */
    public function __construct(
        public readonly AttributeScope $scope,
        public readonly string $code,
        public readonly array $localizedLabels,
        public readonly AttributeDataType $dataType,
        public readonly FieldAssignmentLevel $assignmentLevel,
        public readonly string $fieldGroup,
        public readonly ?string $productTypeId,
        public readonly bool $confirmDistinctField,
        public readonly ?string $unit = null,
        public readonly float $tolerancePercent = 0.0,
        public readonly bool $isSafety = false,
        public readonly ?array $otherMeasures = null,
    ) {}

    public function workspaceIdForScope(string $currentWorkspaceId): ?string
    {
        return $this->scope === AttributeScope::PlatformLibrary ? null : $currentWorkspaceId;
    }
}
