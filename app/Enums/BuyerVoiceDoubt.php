<?php

namespace App\Enums;

/** Why reviews of a model are for staff only, however many there are. */
enum BuyerVoiceDoubt: string
{
    /** The found page is about another generation or version. */
    case OtherVersion = 'other_version';

    /** Many reviews are about used or refurbished items. */
    case UsedGoods = 'used_goods';

    /** Nearly all reviews are from one shop and have the highest rating. */
    case OneShop = 'doubtful';
}
