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
     * @param  list<array{value: string, shown: string, sites: list<string>, maker: bool, extract: bool, sources: list<array{url: string, quote: string, proof: string, maker: bool}>}>  $candidates  best first; only sources with the proof `verified` gave a site
     * @param  list<array{value: string, url: string, quote: string, reason: string}>  $unusable  stated by a page, but the field cannot keep it
     * @param  array<string, array{status: string, value: ?string}>  $policies  the same observations under each rule of confirmation
     */
    public function __construct(
        public string $field,
        public string $status,
        public ?string $value = null,
        public array $candidates = [],
        public array $unusable = [],
        public array $policies = [],
        /** What the second model takes for proven among the candidates. */
        public ?string $chosen = null,
        public EvidenceLevel $level = EvidenceLevel::None,
    ) {}

    /** The chosen value as a person reads it. */
    public function shown(): ?string
    {
        return $this->chosen === null ? null : array_column($this->candidates, 'shown', 'value')[$this->chosen] ?? null;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }
}
