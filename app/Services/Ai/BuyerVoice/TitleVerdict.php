<?php

namespace App\Services\Ai\BuyerVoice;

/** What a title of a shop says about our model. */
enum TitleVerdict
{
    /** The brand, the whole model and the kind of goods are ours, and every word is explained. */
    case Ours;

    /** Nothing in it is foreign, but it says less than our card. */
    case Less;

    /** It has a word nobody has explained. */
    case Words;

    /** The dictionary knows its goods, and they are not ours. */
    case Goods;

    /** Surely another model, or goods for ours. */
    case Other;
}
