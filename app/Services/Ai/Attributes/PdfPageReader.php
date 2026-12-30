<?php

namespace App\Services\Ai\Attributes;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/** The text of a manual or a data sheet: manufacturers often state the characteristics only there. A scan without text stays unread. */
final class PdfPageReader
{
    private const int PAGES = 60;

    /** A packed stream of a foreign file may not grow without end. */
    private const int MAX_STREAM = 32_000_000;

    public function read(string $pdf): ?WebPage
    {
        try {
            $config = new Config;
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(self::MAX_STREAM);
            $document = (new Parser([], $config))->parseContent($pdf);
            $text = $document->getText(self::PAGES);
            $title = $document->getDetails()['Title'] ?? '';
        } catch (Throwable) {
            return null;
        }
        $lines = array_filter(array_map(static fn (string $line): string => trim((string) preg_replace('/\s+/u', ' ', $line)), explode("\n", mb_scrub($text, 'UTF-8'))), filled(...));

        return new WebPage(is_string($title) ? mb_scrub($title, 'UTF-8') : '', [], implode("\n", $lines));
    }
}
