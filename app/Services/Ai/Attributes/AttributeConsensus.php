<?php

namespace App\Services\Ai\Attributes;

use Pdp\Domain;
use Pdp\Rules;
use Throwable;

/**
 * Decides by code what the observations of a model are worth. Only proven observations count: the page was really read,
 * the quote is in its text, and for a number the quote carries that number. A value is confirmed when the site of the
 * manufacturer states it, or at least two different sites do, and no other value is supported as well. Pages, languages
 * and subdomains of one site count once. What is not proven is kept with the reason and proves nothing.
 */
final class AttributeConsensus
{
    /** The rule in force: the manufacturer, or two sites. */
    public const string PRIMARY_OR_TWO = 'primary_or_two';

    /** Two sites, the manufacturer is one of them like any other. */
    public const string TWO = 'two';

    public const string THREE = 'three';

    public const string VERIFIED = 'verified';

    private static ?Rules $suffixes = null;

    public function __construct(private readonly ValueMatcher $matcher) {}

    /**
     * @param  list<AttributeField>  $fields
     * @param  list<array{field: string, value: string, url: string, quote: string}>  $observations
     * @param  array<string, string>  $pages  address => text of the pages the model read, to check the quotes
     * @param  list<string>  $makers  sites of the manufacturer of this product
     * @return array<string, AttributeFinding> by the code of the field, in the order of the fields
     */
    public function decide(array $fields, array $observations, array $pages = [], array $makers = []): array
    {
        $findings = [];

        foreach ($fields as $field) {
            $candidates = $unusable = [];

            foreach ($observations as $observation) {
                if ($observation['field'] !== $field->code || trim($observation['value']) === '') {
                    continue;
                }
                $value = $this->matcher->match($field, $observation['value']);
                if ($value === null) {
                    $unusable[] = [
                        'value' => $observation['value'], 'url' => $observation['url'], 'quote' => $observation['quote'],
                        'reason' => $field->options !== [] ? 'not_in_list' : 'not_a_number',
                    ];

                    continue;
                }
                $proof = $this->proof($field, $value, $observation, $pages);
                $candidates[$value] ??= ['value' => $value, 'shown' => $field->options[$value] ?? $value, 'sites' => [], 'maker' => false, 'sources' => []];
                $candidates[$value]['sources'][] = ['url' => $observation['url'], 'quote' => $observation['quote'], 'proof' => $proof];
                if ($proof === self::VERIFIED) {
                    $candidates[$value]['sites'] = array_values(array_unique([...$candidates[$value]['sites'], self::site($observation['url'])]));
                    $candidates[$value]['maker'] = $candidates[$value]['maker'] || in_array(self::site($observation['url']), $makers, true);
                }
            }

            $candidates = array_values($candidates);
            usort($candidates, static fn (array $a, array $b): int => [$b['maker'], count($b['sites'])] <=> [$a['maker'], count($a['sites'])]);

            $policies = [];
            foreach ([self::PRIMARY_OR_TWO, self::TWO, self::THREE] as $policy) {
                $policies[$policy] = self::judge($candidates, $policy);
            }

            $findings[$field->code] = new AttributeFinding(
                $field->code,
                $policies[self::PRIMARY_OR_TWO]['status'],
                $policies[self::PRIMARY_OR_TWO]['value'],
                $candidates,
                $unusable,
                $policies,
            );
        }

        return $findings;
    }

    /**
     * The same observations under one rule of confirmation, so that rules are compared without a new search.
     * Two values that are both supported well enough are a dispute: a majority does not decide it, more sources do.
     *
     * @param  list<array{value: string, sites: list<string>, maker: bool}>  $candidates
     * @return array{status: string, value: ?string}
     */
    private static function judge(array $candidates, string $policy): array
    {
        $stated = array_values(array_filter($candidates, static fn (array $candidate): bool => $candidate['sites'] !== []));
        $enough = array_values(array_filter($stated, static fn (array $candidate): bool => match ($policy) {
            self::PRIMARY_OR_TWO => $candidate['maker'] || count($candidate['sites']) >= 2,
            self::TWO => count($candidate['sites']) >= 2,
            default => count($candidate['sites']) >= 3,
        }));

        return match (true) {
            $stated === [] => ['status' => AttributeFinding::MISSING, 'value' => null],
            count($enough) === 1 => ['status' => AttributeFinding::CONFIRMED, 'value' => $enough[0]['value']],
            count($stated) === 1 => ['status' => AttributeFinding::SINGLE, 'value' => $stated[0]['value']],
            default => ['status' => AttributeFinding::CONFLICT, 'value' => null],
        };
    }

    /**
     * The site of the manufacturer, when its address carries the name of the brand: the model only says that a page is
     * of the manufacturer, and a shop that is called so by mistake must not confirm a value alone. A shop whose address
     * carries the brand still passes: who owns a site is not known from its address.
     */
    public static function isOfBrand(string $url, ?string $brand): bool
    {
        $name = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $brand));

        return mb_strlen($name) >= 3 && str_contains((string) preg_replace('/[^\p{L}\p{N}]+/u', '', self::site($url)), $name);
    }

    /**
     * One site is one registered domain: `uk.shop.example`, `m.shop.example` and `www.shop.example` are the same shop,
     * `one.co.uk` and `two.co.uk` are not. The public suffix list tells where the registered name starts.
     */
    public static function site(string $url): string
    {
        $host = mb_strtolower((string) parse_url(trim($url), PHP_URL_HOST));
        if ($host === '') {
            return '';
        }

        try {
            self::$suffixes ??= Rules::fromPath(dirname(__DIR__, 4).'/resources/data/public_suffix_list.dat');
            $registered = self::$suffixes->resolve(Domain::fromIDNA2008($host))->registrableDomain()->toString();
        } catch (Throwable) {
            $registered = '';
        }

        return $registered !== '' ? $registered : (string) preg_replace('/^www\./', '', $host);
    }

    /**
     * Why an observation counts or does not. A model can name a page it never read, quote words that are not there, or
     * give a number the quote does not carry; none of that is evidence.
     *
     * @param  array{url: string, quote: string}  $observation
     * @param  array<string, string>  $pages
     */
    private function proof(AttributeField $field, string $value, array $observation, array $pages): string
    {
        $text = $pages[$observation['url']] ?? '';
        $quote = ValueMatcher::plain($observation['quote']);

        return match (true) {
            $text === '' => 'page_not_read',
            $quote === '' => 'no_quote',
            ! str_contains(ValueMatcher::plain($text), $quote) => 'quote_not_on_page',
            $field->isNumber() && $field->options === [] && ! $this->matcher->numberIsIn($value, $observation['quote']) => 'value_not_in_quote',
            default => self::VERIFIED,
        };
    }
}
