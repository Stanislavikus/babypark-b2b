<?php

namespace App\Services\Sources\Records;

use App\Enums\SourceRecordIntakeState;
use Carbon\CarbonInterface;
use InvalidArgumentException;

final readonly class SourceRecordInput
{
    /** @var array<string, mixed> */
    public array $significantFields;

    /** @var array<string, mixed> */
    public array $snapshot;

    /**
     * @param  array<string, mixed>  $significantFields
     * @param  array<string, mixed>  $snapshot
     * @param  list<string>  $hashExcludeKeys
     */
    private function __construct(
        public string $externalModel,
        public string $externalId,
        public ?string $externalUid,
        public ?string $parentExternalId,
        public ?string $sku,
        public ?string $barcode,
        public bool $active,
        public ?CarbonInterface $updatedAt,
        array $significantFields,
        array $snapshot,
        public array $hashExcludeKeys,
        public ?SourceRecordIntakeState $intakeStateOnCreate = null,
    ) {
        $this->significantFields = $significantFields;
        $this->snapshot = $snapshot;
    }

    /**
     * @param  array<string, mixed>  $significantFields
     * @param  array<string, mixed>  $snapshot
     * @param  list<string>  $hashExcludeKeys
     */
    public static function make(
        string $externalModel,
        string $externalId,
        ?string $externalUid,
        ?string $parentExternalId,
        ?string $sku,
        ?string $barcode,
        bool $active,
        ?CarbonInterface $updatedAt,
        array $significantFields,
        array $snapshot,
        array $hashExcludeKeys = [],
        ?SourceRecordIntakeState $intakeStateOnCreate = null,
    ): self {
        if ($externalModel === '' || $externalId === '') {
            throw new InvalidArgumentException('external_model and external_id are required.');
        }

        $sanitizer = new SourceRecordSnapshotSanitizer;

        return new self(
            $externalModel,
            $externalId,
            $externalUid,
            $parentExternalId,
            $sku,
            $barcode,
            $active,
            $updatedAt,
            $sanitizer->sanitize($significantFields),
            $sanitizer->sanitize($snapshot),
            $hashExcludeKeys,
            $intakeStateOnCreate,
        );
    }
}
