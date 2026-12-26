<?php

namespace App\Support\Localization;

/**
 * Fingerprint of a source text, used to tell whether a translation is outdated
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §4):
 * SHA-256 of the text after trimming and collapsing runs of whitespace into one space.
 */
final class TextFingerprint
{
    public static function normalize(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($text));

        // preg_replace returns null on invalid UTF-8; fall back to a byte-wise collapse.
        return $collapsed ?? trim((string) preg_replace('/\s+/', ' ', $text));
    }

    public static function hash(string $text): string
    {
        return hash('sha256', self::normalize($text));
    }
}
