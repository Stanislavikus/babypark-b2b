<?php

namespace App\Services\Ai\Attributes;

/** How well a value is proven. The level is shown and measured; it is no permission to write. */
enum EvidenceLevel: string
{
    /** A confirmed site of the brand states it, and no two other sites agree on something else. */
    case Manufacturer = 'manufacturer';

    /** The card of the brand has it: a fact about the brand, not about the product. */
    case BrandCard = 'brand_card';

    /** Two different sites or more. */
    case TwoSites = 'two_sites';

    /** Sites say different things, and clearly more of them state this value than all others together. */
    case MostSites = 'most_sites';

    /** One site, and nobody says otherwise. Enough only where single sites have proved right (`AttributeConsensus::withSingleSites`). */
    case OneSite = 'one_site';

    /** Sites say different things and the chosen value stands on one of them. */
    case Disputed = 'disputed';

    /** Only the extract of a search result: the page itself was not read. */
    case Extract = 'extract';

    /** «No», because so many sites describe the product and none of them mentions the feature. Only offered. */
    case NotMentioned = 'not_mentioned';

    case None = 'none';
}
