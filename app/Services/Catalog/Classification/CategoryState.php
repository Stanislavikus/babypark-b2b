<?php

namespace App\Services\Catalog\Classification;

enum CategoryState: string
{
    case Verified = 'verified';
    case Revoked = 'revoked';
    case Unverified = 'unverified';
    /** There is no category, by the decision of a person. */
    case NotApplicable = 'not_applicable';
}
