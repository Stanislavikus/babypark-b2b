<?php

namespace App\Services\Ai\Names;

use App\Enums\LocalizedValueOrigin;
use App\Enums\TranslationState;

/** The stored name of a product in one language. */
final readonly class NameValue
{
    public function __construct(
        public string $text,
        public TranslationState $state = TranslationState::Current,
        public ?LocalizedValueOrigin $origin = null,
    ) {}
}
