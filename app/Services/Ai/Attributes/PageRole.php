<?php

namespace App\Services\Ai\Attributes;

/**
 * What a page may prove about the wanted product. A page about another thing is not worthless: the page of an adapter
 * proves what it fits, a test proves its own result. Nothing else is taken from such a page.
 */
enum PageRole: string
{
    /** Exactly the wanted product, also in another colour: every characteristic. */
    case Same = 'same';

    /** A set with the wanted product in it, or the other way round: what is said about the product itself. */
    case Set = 'set';

    /** Another thing that says it fits exactly the wanted product: only whether the two work together. */
    case Fits = 'fits';

    /** A test or a rating in which exactly the wanted product has its own result: only that result. */
    case Test = 'test';

    /** The same family, another version or generation: nothing. */
    case Version = 'version';

    case Other = 'other';

    /** The kind of characteristics this page may prove, besides nothing or everything. */
    public function proves(AttributeEvidence $evidence): bool
    {
        return match ($this) {
            self::Same, self::Set => true,
            self::Fits => $evidence === AttributeEvidence::Compatibility,
            self::Test => $evidence === AttributeEvidence::Test,
            self::Version, self::Other => false,
        };
    }

    public function isTheProduct(): bool
    {
        return $this === self::Same || $this === self::Set;
    }

    /** The page is about something else, so its words must name the wanted model themselves. */
    public function mustNameTheModel(): bool
    {
        return $this === self::Fits || $this === self::Test;
    }
}
