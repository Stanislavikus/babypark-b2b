<?php

namespace App\Services\Ai\Attributes;

/** Where a characteristic can be proven besides the page of the product itself. Said once per product type for every field. */
enum AttributeEvidence: string
{
    /** Nowhere else: sizes, weight, materials, functions. */
    case Product = 'product';

    /** On the page of the other thing the product works together with. */
    case Compatibility = 'compatibility';

    /** At the laboratory or tester whose result the characteristic is. */
    case Test = 'test';

    /** Only at the manufacturer: shops write the country of the brand as the place of production. */
    case Origin = 'origin';

    /** Nowhere on the internet: a price, a date of an offer, a technical flag belongs to the shop. Such a field is not searched. */
    case Shop = 'shop';
}
