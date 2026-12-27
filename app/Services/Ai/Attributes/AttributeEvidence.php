<?php

namespace App\Services\Ai\Attributes;

/** Where a characteristic can be proven besides the page of the product itself. Said once per search for every field. */
enum AttributeEvidence: string
{
    /** Nowhere else: sizes, weight, materials, functions. */
    case Product = 'product';

    /** On the page of the other thing the product works together with. */
    case Compatibility = 'compatibility';

    /** At the laboratory or tester whose result the characteristic is. */
    case Test = 'test';
}
