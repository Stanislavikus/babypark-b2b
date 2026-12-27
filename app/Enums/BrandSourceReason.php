<?php

namespace App\Enums;

/** Where the address of a brand came from. */
enum BrandSourceReason: string
{
    case Person = 'person';
    case OfficialSite = 'official_site';
    case LinkedFromOfficialSite = 'linked';
}
