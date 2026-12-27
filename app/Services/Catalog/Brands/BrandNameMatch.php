<?php

namespace App\Services\Catalog\Brands;

use Illuminate\Support\Str;

/** Whether a site or a picture carries the name of a brand. The name alone proves nothing: shops use it too. */
final readonly class BrandNameMatch
{
    /** Shorter names stand inside too many other words. */
    private const int MIN_PART = 4;

    private string $key;

    public function __construct(private string $name)
    {
        $this->key = self::key($name);
    }

    /** The name is a whole part of the domain itself: `name.com`, `name.com.ua`, but not `name.shop.com`. */
    public function isDomain(string $host): bool
    {
        return $this->key !== ''
            && preg_match('/(?:^|\.)([a-z0-9-]+)\.(?:(?:com?|org?|net)\.)?[a-z]{2,}$/', $host, $found) === 1
            && self::key($found[1]) === $this->key;
    }

    public function isInHost(string $host): bool
    {
        return $this->isDomain($host) || (strlen($this->key) >= self::MIN_PART && str_contains(self::key($host), $this->key));
    }

    public function isInText(string $text): bool
    {
        if ($this->key === '') {
            return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($this->name, '/').'(?![\p{L}\p{N}])/iu', $text) === 1;
        }
        $words = preg_split('/[^a-z0-9]+/', strtolower(Str::ascii($text)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_keys($words) as $start) {
            $joined = '';
            foreach (array_slice($words, $start, 6) as $word) {
                $joined .= $word;
                if ($joined === $this->key) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function key(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($text)));
    }
}
