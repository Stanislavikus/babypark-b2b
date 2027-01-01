<?php

namespace App\Enums;

/**
 * Where a stored localized value came from
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §4).
 */
enum LocalizedValueOrigin: string
{
    case Manual = 'manual';
    case Import = 'import';
    case ChannelReceive = 'channel_receive';
    case AiAccepted = 'ai_accepted';
    case LegacyBackfill = 'legacy_backfill';
}
