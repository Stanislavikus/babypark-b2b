<?php

namespace App\Enums;

/**
 * Derived per-locale state of a localized value. Never stored
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §4).
 */
enum TranslationState: string
{
    case Missing = 'missing';
    case Outdated = 'outdated';
    case Current = 'current';
}
