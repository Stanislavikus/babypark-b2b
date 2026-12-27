<?php

namespace App\Services\Catalog\Brands;

use App\Services\Media\SvgRasterizer;
use App\Support\Media\Exceptions\MediaIngestException;

/** A small picture of a found logo. The file itself comes into the library only when a person chooses it. */
final class BrandLogoPreview
{
    private const int SIDE = 320;

    /** Smaller pictures are icons of a browser tab, not logos. */
    private const int MIN_SIDE = 40;

    private const int MAX_PIXELS = 10_000_000;

    public function __construct(private readonly SvgRasterizer $svg) {}

    /** @return array{preview: string, format: string, width: int, height: int}|null null when it cannot be used */
    public function of(string $bytes): ?array
    {
        $isSvg = SvgRasterizer::isSvg($bytes);
        try {
            $bytes = $isSvg ? $this->svg->png($bytes) : $bytes;
        } catch (MediaIngestException) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || max($info[0], $info[1]) < self::MIN_SIDE || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        $scale = min(1, self::SIDE / max($info[0], $info[1]));
        $small = imagecreatetruecolor($width = max(1, (int) round($info[0] * $scale)), $height = max(1, (int) round($info[1] * $scale)));
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
        if (self::isEmpty($small, $width, $height)) {
            return null;
        }
        ob_start();
        imagepng($small, null, 9);
        $png = (string) ob_get_clean();

        return [
            'preview' => 'data:image/png;base64,'.base64_encode($png),
            'format' => $isSvg ? 'SVG' : strtoupper((string) preg_replace('#^image/(?:x-)?#', '', $info['mime'])),
            'width' => $info[0], 'height' => $info[1],
        ];
    }

    /** One colour or nothing at all: parts of the drawing were left on the page. */
    private static function isEmpty(\GdImage $image, int $width, int $height): bool
    {
        $first = null;
        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                $colour = imagecolorat($image, $x, $y);
                $colour = ($colour >> 24 & 0x7F) > 120 ? -1 : $colour;
                $first ??= $colour;
                if ($colour !== $first) {
                    return false;
                }
            }
        }

        return true;
    }
}
