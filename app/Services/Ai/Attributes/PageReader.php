<?php

namespace App\Services\Ai\Attributes;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Turns the code of a page into text in which a label never loses its value: a row of a table, a pair of a list and a small
 * box of two or three pieces become one line «label: value». No rules for a site, a trade or a language.
 */
final class PageReader
{
    private const array HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    private const array NOT_TEXT = ['script', 'style', 'noscript', 'svg', 'nav', 'footer', 'iframe', 'select', 'button', 'template', 'head'];

    /** A box shorter than this is one statement. */
    private const int SMALL = 220;

    private const int DATA_LINES = 40;

    public function read(string $html, ?string $charset = null): WebPage
    {
        $charset ??= preg_match('/charset=["\']?([\w-]+)/i', substr($html, 0, 3_000), $found) === 1 ? $found[1] : 'UTF-8';
        if (strcasecmp($charset, 'utf-8') !== 0) {
            $html = @mb_convert_encoding($html, 'UTF-8', $charset) ?: $html;
        }

        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.mb_scrub($html, 'UTF-8'), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        $path = new DOMXPath($document);
        $title = self::text($path->query('//title')->item(0));
        $data = $this->data($path);
        $this->removeWhatIsNotAboutTheProduct($path);

        $lines = [];
        $body = $path->query('//body')->item(0);
        if ($body !== null) {
            $this->walk($body, $lines);
        }

        return new WebPage($title, $data, implode("\n", self::withoutRepeats($lines)));
    }

    /** @return list<string> */
    private function data(DOMXPath $path): array
    {
        $lines = [];
        foreach ($path->query('//script[@type="application/ld+json"]') as $script) {
            $open = [json_decode(trim($script->textContent), true)];
            while ($open !== []) {
                $node = array_pop($open);
                if (! is_array($node)) {
                    continue;
                }
                if (in_array('Product', (array) ($node['@type'] ?? []), true)) {
                    $brand = $node['brand'] ?? null;
                    $lines[] = 'product: '.implode(' | ', array_filter(array_map(
                        static fn (mixed $value): string => is_scalar($value) ? self::clean((string) $value) : '',
                        [$node['name'] ?? null, is_array($brand) ? ($brand['name'] ?? null) : $brand, $node['sku'] ?? null, $node['gtin13'] ?? $node['gtin'] ?? null, $node['mpn'] ?? null, $node['color'] ?? null],
                    )));
                    foreach ((array) ($node['additionalProperty'] ?? []) as $property) {
                        if (is_array($property) && is_scalar($property['name'] ?? null) && is_scalar($property['value'] ?? null)) {
                            $lines[] = self::clean($property['name'].': '.$property['value']);
                        }
                    }
                    if (is_string($node['description'] ?? null)) {
                        $lines[] = mb_substr(self::clean(strip_tags(str_replace('<', ' <', html_entity_decode($node['description'])))), 0, 2_500);
                    }
                }
                array_push($open, ...array_filter(array_values($node), is_array(...)));
            }
        }

        return array_slice(array_values(array_filter($lines, filled(...))), 0, self::DATA_LINES);
    }

    /** Scripts, menus, and lists of other goods: boxes that are mostly links and hold no main heading. */
    private function removeWhatIsNotAboutTheProduct(DOMXPath $path): void
    {
        $names = implode(' or ', array_map(static fn (string $name): string => "self::{$name}", self::NOT_TEXT));
        foreach (iterator_to_array($path->query("//*[{$names}] | //comment()")) as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach (iterator_to_array($path->query('//ul | //ol | //div | //section | //header | //aside')) as $box) {
            if ($path->query('ancestor::body', $box)->length === 0 || $path->query('.//h1', $box)->length > 0) {
                continue;
            }
            $all = mb_strlen(self::text($box));
            if ($all <= 150) {
                continue;
            }
            $links = 0;
            foreach ($path->query('.//a', $box) as $link) {
                $links += mb_strlen(self::text($link));
            }
            if ($links > 0.7 * $all) {
                $box->parentNode?->removeChild($box);
            }
        }
    }

    /** @param list<string> $lines */
    private function walk(DOMNode $parent, array &$lines): void
    {
        foreach ($parent->childNodes as $node) {
            $text = self::text($node);
            if ($text === '') {
                continue;
            }
            if (! $node instanceof DOMElement) {
                $lines[] = $text;

                continue;
            }
            $name = strtolower($node->nodeName);
            $isSmall = mb_strlen($text) <= self::SMALL;
            $holdsStructure = self::holds($node, ['li', 'table', 'dl', 'tr', ...self::HEADINGS]);

            if (in_array($name, self::HEADINGS, true)) {
                $lines[] = '## '.$text;
            } elseif ($name === 'table' && ! self::holds($node, ['table'])) {
                foreach ($node->getElementsByTagName('tr') as $row) {
                    $lines[] = implode(': ', self::pieces($row));
                }
            } elseif ($name === 'dl') {
                array_push($lines, ...self::pairs($node));
            } elseif ($isSmall && ! $holdsStructure && in_array(count($pieces = self::pieces($node)), [2, 3], true)) {
                $lines[] = implode(': ', array_map(static fn (string $piece): string => rtrim($piece, ':'), $pieces));
            } elseif ($name === 'p' || ($isSmall && ! $holdsStructure && self::elements($node) <= 1) || self::elements($node) === 0) {
                $lines[] = $text;
            } else {
                $this->walk($node, $lines);
            }
        }
    }

    /** @return list<string> */
    private static function pairs(DOMElement $list): array
    {
        $lines = $labels = [];
        foreach ((new DOMXPath($list->ownerDocument))->query('.//dt | .//dd', $list) as $item) {
            $text = self::text($item);
            if ($item->nodeName === 'dt') {
                $labels[] = $text;
            } else {
                $lines[] = $labels === [] ? $text : implode(' / ', $labels).': '.$text;
                $labels = [];
            }
        }

        return [...$lines, ...$labels];
    }

    /** @return list<string> own pieces of text of an element, one for each child */
    private static function pieces(DOMElement $element): array
    {
        return array_values(array_filter(array_map(self::text(...), iterator_to_array($element->childNodes)), filled(...)));
    }

    private static function elements(DOMElement $element): int
    {
        return count(array_filter(iterator_to_array($element->childNodes), static fn (DOMNode $node): bool => $node instanceof DOMElement && self::text($node) !== ''));
    }

    /** @param list<string> $names */
    private static function holds(DOMElement $element, array $names): bool
    {
        return array_any($names, static fn (string $name): bool => $element->getElementsByTagName($name)->length > 0);
    }

    /** Words of neighbouring elements never grow together. */
    private static function text(?DOMNode $node): string
    {
        if ($node === null || $node instanceof DOMComment) {
            return '';
        }
        if ($node instanceof DOMText) {
            return self::clean($node->data);
        }
        $parts = [];
        foreach ($node->childNodes as $child) {
            $parts[] = self::text($child);
        }

        return implode(' ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $text));
    }

    /**
     * Only a long line or a pair said again is a repeat: a short one may be the value of another label.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function withoutRepeats(array $lines): array
    {
        $kept = $seen = [];
        foreach ($lines as $line) {
            $key = mb_strtolower($line);
            if ($line === '' || end($kept) === $line) {
                continue;
            }
            if (mb_strlen($line) >= 25 || str_contains($line, ': ')) {
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $kept[] = $line;
        }

        return $kept;
    }
}
