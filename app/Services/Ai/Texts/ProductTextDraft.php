<?php

namespace App\Services\Ai\Texts;

/** Texts prepared for one product, and what was left out with the reason. */
final readonly class ProductTextDraft
{
    /**
     * @param  array<string, array<string, string>>  $texts  field => language => text that passed the checks
     * @param  array<string, array<string, string>>  $doubts  field => language => why a person has to look at a text that is in `texts`
     * @param  list<array{field: string, locale: string, reason: string}>  $rejected
     * @param  string  $dataHash  data of the product the texts were written from
     * @param  array<string, string>  $otherTexts  field.language => hash of a common text the model was given for a channel
     */
    public function __construct(public int $productId, public array $texts, public array $rejected, public string $costUsd = '0', public array $doubts = [], public string $dataHash = '', public array $otherTexts = []) {}
}
