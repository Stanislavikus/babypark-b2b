<?php

namespace App\Services\Catalog\Brands;

/** An address of a brand: a whole site, or a section of a site that belongs to several brands. */
final readonly class BrandAddress
{
    private const int MAX_HOST = 253;

    private const int MAX_PATH = 255;

    private function __construct(public string $host, public string $path) {}

    /** Null when the text is no public web address or covers more than one owner, like «com.ua». */
    public static function parse(?string $text): ?self
    {
        $text = trim((string) $text);
        if ($text === '' || preg_match('/\s/', $text) === 1) {
            return null;
        }
        $parts = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $text) === 1 ? $text : 'https://'.$text);
        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }

        $host = idn_to_ascii(mb_strtolower(rtrim($parts['host'], '.')), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        $host = $host === false ? '' : (string) preg_replace('/^www\./', '', $host);
        $path = rtrim((string) preg_replace('#/+#', '/', $parts['path'] ?? ''), '/');
        $isSite = preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:[a-z]{2,}|xn--[a-z0-9-]+)$/', $host) === 1
            && preg_match('/^(?:com?|org?|net|edu|gov?|ac|in|ne|biz|info)\.[a-z]{2}$/', $host) === 0;

        return $isSite && strlen($host) <= self::MAX_HOST && strlen($path) <= self::MAX_PATH ? new self($host, $path) : null;
    }

    public function covers(self $page): bool
    {
        return $this->isSiteOf($page->host) && ($this->path === '' || str_starts_with($page->path.'/', $this->path.'/'));
    }

    public function isSiteOf(string $host): bool
    {
        return $host === $this->host || str_ends_with($host, '.'.$this->host);
    }

    /** The own part of the domain, the same for every country: `name` in `shop.name.co.uk`. */
    public function label(): string
    {
        return preg_match('/(?:^|\.)([a-z0-9-]+)\.(?:(?:com?|org?|net)\.)?[a-z0-9-]{2,}$/', $this->host, $found) === 1 ? $found[1] : $this->host;
    }

    public function text(): string
    {
        return (idn_to_utf8($this->host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $this->host).$this->path;
    }
}
