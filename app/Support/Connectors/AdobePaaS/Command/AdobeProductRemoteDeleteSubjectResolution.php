<?php

namespace App\Support\Connectors\AdobePaaS\Command;

final readonly class AdobeProductRemoteDeleteSubjectResolution
{
    private function __construct(
        public ?AdobeProductRemoteDeleteSubject $subject,
        public ?string $reasonCode,
        public bool $ambiguous,
    ) {}

    public static function resolved(AdobeProductRemoteDeleteSubject $subject): self
    {
        return new self($subject, null, false);
    }

    public static function notResolvable(string $reasonCode): self
    {
        return new self(null, $reasonCode, false);
    }

    public static function ambiguous(string $reasonCode): self
    {
        return new self(null, $reasonCode, true);
    }

    public function isResolved(): bool
    {
        return $this->subject !== null;
    }
}
