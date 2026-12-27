<?php

namespace App\Services\Catalog\Brands;

use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Throwable;

/** Opens public pages of brands through the protected transport: private addresses are refused there. */
final class BrandSiteReader
{
    private const int MAX_REDIRECTS = 5;

    private const int MAX_PAGE_BYTES = 6 * 1024 * 1024;

    private const int MAX_IMAGE_BYTES = 3 * 1024 * 1024;

    private const int MAX_INLINE_SVG = 200_000;

    /** Width of an inline drawing divided by its height. */
    private const float MIN_INLINE_WIDTH = 1.4;

    private const int MAX_LOGOS = 8;

    private const int MAX_TEXT = 2_500;

    private const string USER_AGENT = 'Mozilla/5.0 (compatible; ProductDataPlatform/1.0)';

    public function __construct(private readonly ConnectorHttpTransport $transport) {}

    public function open(string $url, BrandNameMatch $brand): ?BrandSite
    {
        [$visited, $html] = $this->get($url, 'text/html,application/xhtml+xml', self::MAX_PAGE_BYTES) ?? [[], ''];
        $uri = end($visited);
        $address = $uri === false ? null : BrandAddress::parse((string) $uri);
        if ($address === null || trim($html) === '') {
            return null;
        }
        // The server stands in some country, so «name.com» may have sent it to «name.at». The first address of the same name counts.
        $entry = array_find($visited, static fn (Uri $step): bool => BrandAddress::parse((string) $step)?->label() === $address->label()) ?? $uri;
        $links = self::links($page = self::page($html), $uri);
        if ($entry->getHost() !== $uri->getHost()) {
            $links[] = ['url' => (string) $uri, 'language' => null];
        }

        $language = strtolower(substr(trim((string) $page->evaluate('string(//html/@lang)')), 0, 12));

        return new BrandSite(
            $entry->getScheme().'://'.$entry->getHost(), BrandAddress::parse($entry->getHost()) ?? $address,
            mb_substr(trim((string) $page->evaluate('string(//title)')).' '.trim((string) $page->evaluate('string(//meta[@property="og:site_name"]/@content)')), 0, 500),
            preg_match('/^[a-z]{2,3}(-[a-z0-9]+)?$/', $language) === 1 ? $language : null,
            $links, self::logos($page, $uri, $address, $brand), self::text($page),
        );
    }

    /** Bytes of a picture, or null when the server does not give them. */
    public function image(string $url): ?string
    {
        return $this->get($url, 'image/avif,image/webp,image/png,image/jpeg,image/gif,image/svg+xml', self::MAX_IMAGE_BYTES)[1] ?? null;
    }

    /** @return array{0: non-empty-list<Uri>, 1: string}|null the opened addresses, the last one gave the body */
    private function get(string $url, string $accept, int $maxBytes): ?array
    {
        try {
            $uri = new Uri($url);
            $visited = [];
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                if (! in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '' || $uri->getUserInfo() !== '') {
                    return null;
                }
                $visited[] = $uri;
                $response = $this->transport->send(new ConnectorOutboundRequest(
                    new Request('GET', $uri->withFragment(''), ['Accept' => $accept, 'Accept-Language' => 'en', 'User-Agent' => self::USER_AGENT]),
                    new ConnectorTransportLimits(connectTimeoutSeconds: 5.0, totalTimeoutSeconds: 20.0, maxResponseBodyBytes: $maxBytes),
                ));
                if ($response->statusCode === 200) {
                    return [$visited, $response->body];
                }
                $location = array_change_key_case($response->headers)['location'][0] ?? '';
                if ($location === '' || ! in_array($response->statusCode, [301, 302, 303, 307, 308], true)) {
                    return null;
                }
                $uri = UriResolver::resolve($uri, new Uri($location));
            }
        } catch (ConnectorTransportException|Throwable) {
            // A site that does not answer gives no data; the search goes on with the others.
        }

        return null;
    }

    private static function page(string $html): DOMXPath
    {
        $document = new DOMDocument;
        // The prefix tells the parser the encoding; without it letters outside ASCII are broken.
        @$document->loadHTML('<?xml encoding="utf-8"?>'.mb_convert_encoding($html, 'UTF-8', self::encoding($html)), LIBXML_NONET | LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    private static function encoding(string $html): string
    {
        $isNamed = preg_match('/<meta[^>]+charset=["\']?([a-z0-9_-]+)/i', substr($html, 0, 4096), $found) === 1;

        return $isNamed && in_array(strtolower($found[1]), array_map(strtolower(...), mb_list_encodings()), true) ? $found[1] : 'UTF-8';
    }

    private static function text(DOMXPath $page): string
    {
        $parts = [];
        foreach ($page->query('//meta[@name="description" or @property="og:description"]/@content | //h1 | //h2 | //h3 | //a') ?: [] as $node) {
            $part = trim((string) preg_replace('/\s+/u', ' ', $node->nodeValue ?? ''));
            if (mb_strlen($part) > 2) {
                $parts[mb_strtolower($part)] ??= mb_substr($part, 0, 200);
            }
        }

        return mb_substr(implode('; ', $parts), 0, self::MAX_TEXT);
    }

    /** @return list<array{url: string, language: ?string}> */
    private static function links(DOMXPath $page, Uri $base): array
    {
        $links = [];
        foreach ($page->query('//a[@href] | //link[@rel="alternate"][@hreflang]') ?: [] as $element) {
            $url = $element instanceof DOMElement ? self::absolute($base, $element->getAttribute('href')) : null;
            if ($url !== null) {
                $language = strtolower($element->getAttribute('hreflang'));
                $links[] = ['url' => $url, 'language' => preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $language) === 1 ? $language : null];
            }
        }

        return $links;
    }

    /**
     * The site names a picture as its logo, or two of three signs agree: it is a link to the first page, its name says «logo»,
     * its name names the brand. Signs of payment systems, awards and banners have at most one.
     *
     * @return list<array{url: ?string, svg: ?string}>
     */
    private static function logos(DOMXPath $page, Uri $base, BrandAddress $site, BrandNameMatch $brand): array
    {
        $found = [];
        $add = static function (int $score, ?string $url, ?string $svg = null) use (&$found): void {
            $key = $url ?? md5((string) $svg);
            if (($url !== null || $svg !== null) && ($found[$key]['score'] ?? -1) < $score) {
                $found[$key] = ['score' => $score, 'url' => $url, 'svg' => $svg];
            }
        };

        foreach ($page->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            foreach (self::organisationLogos(json_decode($script->textContent, true)) as $logo) {
                $add(5, self::absolute($base, $logo));
            }
        }
        foreach ($page->query('//img') ?: [] as $image) {
            if (! $image instanceof DOMElement) {
                continue;
            }
            $url = self::absolute($base, $image->getAttribute('src') ?: ($image->getAttribute('data-src') ?: strtok($image->getAttribute('srcset'), ' ,') ?: ''));
            $words = implode(' ', [basename((string) parse_url((string) $url, PHP_URL_PATH)), $image->getAttribute('alt'), $image->getAttribute('title'), $image->getAttribute('class'), $image->getAttribute('id')]);
            $isLogo = stripos($words, 'logo') !== false;
            $isNamed = $brand->isInText($words);
            $isHome = self::isLinkToFirstPage($image, $base, $site);
            if ((int) $isHome + (int) $isLogo + (int) $isNamed >= 2) {
                $add(($isHome ? 3 : 0) + ($isNamed ? 2 : 0) + ($isLogo ? 1 : 0), $url);
            }
        }
        foreach ($page->query('//svg') ?: [] as $drawing) {
            if (! $drawing instanceof DOMElement || ! self::isLinkToFirstPage($drawing, $base, $site)) {
                continue;
            }
            $svg = self::standalone($drawing);
            if ($svg !== null) {
                $add(4, null, $svg);
            }
        }
        usort($found, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_map(static fn (array $logo): array => ['url' => $logo['url'], 'svg' => $logo['svg']], array_slice($found, 0, self::MAX_LOGOS));
    }

    /** @return list<string> */
    private static function organisationLogos(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }
        $types = (array) ($data['@type'] ?? []);
        $logo = array_intersect($types, ['Organization', 'Corporation', 'Brand', 'OnlineStore', 'Store']) === [] ? null : ($data['logo'] ?? null);
        $logo = is_array($logo) ? ($logo['url'] ?? $logo['contentUrl'] ?? $logo[0] ?? null) : $logo;
        $found = is_string($logo) && $logo !== '' ? [$logo] : [];
        foreach ($data as $part) {
            array_push($found, ...self::organisationLogos($part));
        }

        return $found;
    }

    private static function isLinkToFirstPage(DOMElement $element, Uri $base, BrandAddress $site): bool
    {
        for ($node = $element->parentNode, $depth = 0; $node instanceof DOMElement && $depth < 5; $node = $node->parentNode, $depth++) {
            if ($node->nodeName !== 'a') {
                continue;
            }
            $href = trim($node->getAttribute('href'));
            $target = $href === '' || $href[0] === '#' ? null : BrandAddress::parse(self::absolute($base, $href));

            // The first page of a language, like /en or /en-us/, is a first page too.
            return $target !== null && $target->host === $site->host && preg_match('#^(?:/[a-z]{2}(?:[-_][a-z]{2})?){0,2}$#i', $target->path) === 1;
        }

        return false;
    }

    private static function standalone(DOMElement $drawing): ?string
    {
        // A drawing made of parts that stand elsewhere on the page is empty without them.
        if ($drawing->getElementsByTagName('use')->length > 0) {
            return null;
        }
        $viewBox = $drawing->getAttribute('viewbox');
        // Arrows and other signs of a menu are square; a name is wider than high.
        $size = preg_split('/[\s,]+/', trim($viewBox)) ?: [];
        if (count($size) !== 4 || (float) $size[3] <= 0 || (float) $size[2] / (float) $size[3] < self::MIN_INLINE_WIDTH) {
            return null;
        }
        // The parser of HTML turns names into lower case, and a drawing cares about them.
        $drawing->removeAttribute('viewbox');
        $drawing->setAttribute('viewBox', $viewBox);
        $drawing->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        $drawing->removeAttribute('class');
        $svg = (string) $drawing->ownerDocument?->saveXML($drawing);
        $svg = str_replace(['<lineargradient', '</lineargradient', '<radialgradient', '</radialgradient', '<clippath', '</clippath', 'gradientunits=', 'gradienttransform='],
            ['<linearGradient', '</linearGradient', '<radialGradient', '</radialGradient', '<clipPath', '</clipPath', 'gradientUnits=', 'gradientTransform='], $svg);

        return strlen($svg) <= self::MAX_INLINE_SVG ? $svg : null;
    }

    private static function absolute(Uri $base, string $address): ?string
    {
        $address = trim($address);
        if ($address === '' || preg_match('/^(?:data|javascript|mailto|tel):/i', $address) === 1) {
            return null;
        }
        try {
            $url = (string) UriResolver::resolve($base, new Uri(str_replace(' ', '%20', $address)))->withFragment('');
        } catch (Throwable) {
            return null;
        }

        return strlen($url) <= 2048 && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }
}
