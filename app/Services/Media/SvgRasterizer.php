<?php

namespace App\Services\Media;

use App\Support\Media\Exceptions\MediaIngestException;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Turns a drawing into a PNG, so that no SVG is ever stored or shown: it may carry scripts and addresses of other servers.
 * librsvg runs no scripts, and a drawing given without its own address may not open any file or address.
 */
final class SvgRasterizer
{
    /** Longer side of the result; enough for a logo on any screen. */
    private const int SIZE = 1000;

    private const int MAX_BYTES = 2 * 1024 * 1024;

    private const int SECONDS = 10;

    public static function isSvg(string $bytes): bool
    {
        return preg_match('/<svg[\s>]/i', substr($bytes, 0, 4096)) === 1;
    }

    /** @throws MediaIngestException */
    public function png(string $svg): string
    {
        // Entities can blow up a small file, and a drawing of a logo needs none.
        if (strlen($svg) > self::MAX_BYTES || stripos($svg, '<!ENTITY') !== false) {
            throw MediaIngestException::svgUnsafe();
        }

        try {
            $result = Process::timeout(self::SECONDS)->input($svg)->run([
                'rsvg-convert', '--format=png', '--keep-aspect-ratio', '--width='.self::SIZE, '--height='.self::SIZE,
            ]);
        } catch (Throwable) {
            throw MediaIngestException::svgUnsupported();
        }
        if ($result->exitCode() === 127) {
            throw MediaIngestException::svgUnsupported();
        }
        $png = $result->output();
        if (! $result->successful() || ! str_starts_with($png, "\x89PNG")) {
            throw MediaIngestException::svgUnsafe();
        }

        return $png;
    }
}
