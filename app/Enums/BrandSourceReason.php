<?php

namespace App\Enums;

/** Where the address of a brand came from. */
enum BrandSourceReason: string
{
    case Person = 'person';
    case OfficialSite = 'official_site';
    /** Named by a model as another possible site, or as the site of some categories. */
    case Named = 'named';
    case LinkedFromOfficialSite = 'linked';
}
