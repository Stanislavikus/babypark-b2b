<?php

namespace App\Services\Ai\Attributes;

/** What the search established about one characteristic of one product. */
final readonly class AttributeFinding
{
    /** The manufacturer states the value, or at least two sites state it and no other value has as many. */
    public const string CONFIRMED = 'confirmed';

    /** Stated by one site only. */
    public const string SINGLE = 'single';

    /** Sites state different values and none of them leads. */
    public const string CONFLICT = 'conflict';

    public const string MISSING = 'missing';

    /**
     * @param  ?string  $value  as the field keeps it: the code of an option or a plain number
     * @param  list<array{value: string, shown: string, sites: list<string>, maker: bool, sources: list<array{url: string, quote: string, quote_found: ?bool}>}>  $candidates  best first
     * @param  list<array{value: string, url: string, quote: string, reason: string}>  $unusable  stated by a page, but the field cannot keep it
     */
    public function __construct(
        public string $field,
        public string $status,
        public ?string $value = null,
        public array $candidates = [],
        public array $unusable = [],
    ) {}

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }
}
