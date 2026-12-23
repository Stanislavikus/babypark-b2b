<?php

namespace App\Services\Ai\Names;

/** Value of a matrix field. */
final readonly class NameField
{
    /** @param array<string, string> $texts language => text, only where the field itself has one for that language */
    public function __construct(public string $text, public array $texts = []) {}
}
