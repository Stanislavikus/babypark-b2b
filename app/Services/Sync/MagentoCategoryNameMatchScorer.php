<?php

namespace App\Services\Sync;

final class MagentoCategoryNameMatchScorer
{
    private const float GREEN_THRESHOLD = 0.85;

    public function greenThreshold(): float
    {
        return self::GREEN_THRESHOLD;
    }

    public function isGreenMatch(string $masterName, ?string $masterParentName, string $magentoLeafName, ?string $magentoParentSegment): bool
    {
        return $this->score($masterName, $masterParentName, $magentoLeafName, $magentoParentSegment) >= self::GREEN_THRESHOLD;
    }

    public function score(
        string $masterName,
        ?string $masterParentName,
        string $magentoLeafName,
        ?string $magentoParentSegment,
    ): float {
        $leafScore = $this->similarity($masterName, $magentoLeafName);
        $parentScore = 0.0;

        if ($masterParentName !== null && $magentoParentSegment !== null) {
            $parentScore = $this->similarity($masterParentName, $magentoParentSegment);
        }

        return max($leafScore, $parentScore);
    }

    private function similarity(string $left, string $right): float
    {
        $left = $this->normalize($left);
        $right = $this->normalize($right);

        if ($left === '' || $right === '') {
            return 0.0;
        }

        if ($left === $right) {
            return 1.0;
        }

        similar_text($left, $right, $percent);

        return max(0.0, min(1.0, $percent / 100));
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));

        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_D);

            if (is_string($normalized)) {
                $value = preg_replace('/\p{M}+/u', '', $normalized) ?? $normalized;
            }
        }

        $value = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }
}
