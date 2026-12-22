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
        public bool $suppressChangeOutcome = false,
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
        bool $suppressChangeOutcome = false,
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
            $suppressChangeOutcome,
        );
    }

    public function withSuppressChangeOutcome(bool $suppressChangeOutcome): self
    {
        return self::make(
            externalModel: $this->externalModel,
            externalId: $this->externalId,
            externalUid: $this->externalUid,
            parentExternalId: $this->parentExternalId,
            sku: $this->sku,
            barcode: $this->barcode,
            active: $this->active,
            updatedAt: $this->updatedAt,
            significantFields: $this->significantFields,
            snapshot: $this->snapshot,
            hashExcludeKeys: $this->hashExcludeKeys,
            intakeStateOnCreate: $this->intakeStateOnCreate,
            suppressChangeOutcome: $suppressChangeOutcome,
        );
    }
}
