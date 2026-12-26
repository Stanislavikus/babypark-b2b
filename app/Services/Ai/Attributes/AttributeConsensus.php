<?php

namespace App\Services\Ai\Attributes;

/**
 * Decides by code what the observations of a model are worth. A value counts as confirmed when the site of the manufacturer
 * states it, or at least two different sites do; one page of a shop is never enough, however sure the model sounds. Pages of
 * the same site count once, and a quote that is not in the text of its page does not count at all.
 */
final class AttributeConsensus
{
    public const int SITES_TO_CONFIRM = 2;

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
                $candidates[$value] ??= ['value' => $value, 'shown' => $field->options[$value] ?? $value, 'sites' => [], 'maker' => false, 'sources' => []];
                $found = self::quoteFound($observation, $pages);
                $candidates[$value]['sources'][] = ['url' => $observation['url'], 'quote' => $observation['quote'], 'quote_found' => $found];
                // Words that are not on the page the model named are kept for the report and prove nothing.
                if ($found !== false) {
                    $candidates[$value]['sites'] = array_values(array_unique([...$candidates[$value]['sites'], self::site($observation['url'])]));
                    $candidates[$value]['maker'] = $candidates[$value]['maker'] || in_array(self::site($observation['url']), $makers, true);
                }
            }

            $candidates = array_values($candidates);
            usort($candidates, static fn (array $a, array $b): int => [$b['maker'], count($b['sites'])] <=> [$a['maker'], count($a['sites'])]);
            $first = count($candidates[0]['sites'] ?? []);
            $second = count($candidates[1]['sites'] ?? []);
            // The manufacturer is believed about its own product; without it the leading value needs two sites and no equal rival.
            $proven = count(array_filter($candidates, static fn (array $candidate): bool => $candidate['maker']));

            $status = match (true) {
                $first === 0 => AttributeFinding::MISSING,
                $proven === 1 => AttributeFinding::CONFIRMED,
                $proven === 0 && $first >= self::SITES_TO_CONFIRM && $second < $first => AttributeFinding::CONFIRMED,
                $second === 0 => AttributeFinding::SINGLE,
                default => AttributeFinding::CONFLICT,
            };

            $findings[$field->code] = new AttributeFinding(
                $field->code,
                $status,
                in_array($status, [AttributeFinding::CONFIRMED, AttributeFinding::SINGLE], true) ? $candidates[0]['value'] : null,
                $candidates,
                $unusable,
            );
        }

        return $findings;
    }

    /**
     * The site of the manufacturer, when its address carries the name of the brand: the model only says that a page is
     * of the manufacturer, and a shop that is called so by mistake must not confirm a value alone.
     */
    public static function isOfBrand(string $url, ?string $brand): bool
    {
        $name = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $brand));

        return mb_strlen($name) >= 3 && str_contains((string) preg_replace('/[^\p{L}\p{N}]+/u', '', self::site($url)), $name);
    }

    /** Two pages of one shop are one site; a shop and the manufacturer are two. */
    public static function site(string $url): string
    {
        return (string) preg_replace('/^www\./', '', mb_strtolower((string) parse_url(trim($url), PHP_URL_HOST)));
    }

    /**
     * Null: the page was not among the read ones, so the quote could not be checked.
     *
     * @param  array{url: string, quote: string}  $observation
     * @param  array<string, string>  $pages
     */
    private static function quoteFound(array $observation, array $pages): ?bool
    {
        $text = $pages[$observation['url']] ?? null;
        $quote = ValueMatcher::plain($observation['quote']);
        if ($text === null || $text === '' || $quote === '') {
            return null;
        }

        return str_contains(ValueMatcher::plain($text), $quote);
    }
}
