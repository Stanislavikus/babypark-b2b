<?php

namespace App\Services\Sync;

final class MagentoCategoryNameMatchScorer
{
    private const float GREEN_THRESHOLD = 0.85;

    /** @var array<string, string> */
    private array $normalized = [];

    public function greenThreshold(): float
    {
        return self::GREEN_THRESHOLD;
    }

    public function isGreenMatch(string $masterName, ?string $masterParentName, string $magentoLeafName, ?string $magentoParentSegment): bool
    {
        return $this->score($masterName, $masterParentName, $magentoLeafName, $magentoParentSegment) >= self::GREEN_THRESHOLD;
    }

    /**
     * How well the names of two categories match. The parent never makes a match by itself:
     * every category under one parent would otherwise look like a perfect match.
     */
    public function score(
        string $masterName,
        ?string $masterParentName,
        string $magentoLeafName,
        ?string $magentoParentSegment,
    ): float {
        $leafScore = $this->similarity($masterName, $magentoLeafName);

        return max($leafScore, $leafScore * 0.85 + $this->parentScore($masterParentName, $magentoParentSegment) * 0.15);
    }

    /** Tells categories with the same name apart ("Accessories" under two different parents). */
    public function parentScore(?string $masterParentName, ?string $magentoParentSegment): float
    {
        return $masterParentName !== null && $magentoParentSegment !== null
            ? $this->similarity($masterParentName, $magentoParentSegment)
            : 0.0;
    }

    private function similarity(string $left, string $right): float
    {
        $left = $this->normalized[$left] ??= $this->normalize($left);
        $right = $this->normalized[$right] ??= $this->normalize($right);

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
