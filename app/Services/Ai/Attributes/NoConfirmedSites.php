<?php

namespace App\Services\Ai\Attributes;

/** Until brands keep their confirmed sites, nobody is the manufacturer and a value needs two sites. */
final class NoConfirmedSites implements OfficialPages
{
    public function confirms(string $url, AttributeSubject $subject): bool
    {
        return false;
    }
}
