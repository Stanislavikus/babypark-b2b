<?php

namespace App\Services\Catalog\Classification;

/** Where the category of a product came from. A confirmation does not change it. */
enum CategorySource: string
{
    case Person = 'person';
    case Rule = 'rule';
    case Source = 'source';
    case Seed = 'seed';
    case Unknown = 'unknown';
}
