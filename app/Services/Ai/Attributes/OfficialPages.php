<?php

namespace App\Services\Ai\Attributes;

/**
 * Whether a page belongs to the manufacturer. The answer comes from the confirmed sites kept with the brand, never from
 * the address looking like the brand: shops and distributors carry its name too.
 */
interface OfficialPages
{
    /** @return list<string> confirmed sites of the brand, to search on them */
    public function sites(AttributeSubject $subject): array;

    public function confirms(string $url, AttributeSubject $subject): bool;
}
