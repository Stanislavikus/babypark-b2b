<?php

namespace App\Enums;

/** What a statement or question about health or safety is about. One decision of a person may hold for a whole topic. */
enum BuyerVoiceTopic: string
{
    case Treatment = 'treatment';
    case Body = 'body';
    case Injury = 'injury';
    case Child = 'child';
    case Heat = 'heat';
    case Electricity = 'electricity';
    case Other = 'other';

    /** For the model that chooses one of them. */
    public const INSTRUCTION = '«treatment» for treatment, pain, sleep or another health effect, «body» for skin, hair, smell or allergy, «injury» for falling, cutting or another injury, «child» for the safety of a child, «heat» for heat, burns or fire, «electricity» for electric shock or a battery that swells or explodes, «other» for any other danger';
}
