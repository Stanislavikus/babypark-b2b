<?php

namespace App\Services\Ai\Texts;

/** Texts prepared for one product, and what was left out with the reason. */
final readonly class ProductTextDraft
{
    /**
     * @param  array<string, array<string, string>>  $texts  field => language => text that passed the checks
     * @param  list<array{field: string, locale: string, reason: string}>  $rejected
     */
    public function __construct(public int $productId, public array $texts, public array $rejected, public string $costUsd = '0') {}
}
