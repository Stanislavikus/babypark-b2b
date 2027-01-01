<?php

namespace App\Services\Localization;

/**
 * Result of a ProductLocalizedValueWriter operation.
 *
 * `status` describes the stored value together with its provenance row:
 * created / updated (value or provenance changed) / deleted (clear removed the value) / no_op.
 */
final readonly class LocalizedValueWriteResult
{
    public const Created = 'created';

    public const Updated = 'updated';

    public const Deleted = 'deleted';

    public const NoOp = 'no_op';

    /**
     * @param  self::Created|self::Updated|self::Deleted|self::NoOp  $status
     */
    public function __construct(
        public string $status,
        public bool $projectionChanged = false,
    ) {}

    public function isMutation(): bool
    {
        return $this->status !== self::NoOp;
    }
}
