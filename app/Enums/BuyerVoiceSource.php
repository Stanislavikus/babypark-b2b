<?php

namespace App\Enums;

/** Who can answer a question of a buyer. A characteristic about the same thing is not yet an answer. */
enum BuyerVoiceSource: string
{
    /** The value of a characteristic: size, weight, material, what is in the box, whether a part or a function is there. */
    case Fact = 'fact';

    /** Only the maker may state it: what the product is made for, whom it suits, what it withstands. */
    case Maker = 'maker';

    /** Only people who have used it know: how stable, comfortable, loud or durable it is. */
    case Experience = 'experience';

    /** For the model that chooses one of them. */
    public const INSTRUCTION = '«fact» when the value of one characteristic of a data sheet settles it: a size, weight, material, number, what is in the box, whether a part or a function is there; «maker» when only the manufacturer can state it: whom or what the product is made for, from what age, what it is compatible with or withstands, whether it works in a certain way, such as folding with one hand; «experience» when only people who have used the product know it: how well, stably, reliably, comfortably, loudly, clearly or for how long it works in real use';
}
