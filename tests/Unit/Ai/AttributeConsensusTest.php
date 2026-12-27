<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Attributes\AttributeConsensus;
use App\Services\Ai\Attributes\AttributeField;
use App\Services\Ai\Attributes\AttributeFinding;
use App\Services\Ai\Attributes\ValueMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AttributeConsensusTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string}> */
    public static function values(): iterable
    {
        yield 'decimal comma' => ['weight', '12,5', '12.5'];
        yield 'thousands with a space' => ['weight', '22 999.00', '22999'];
        yield 'thousands with a dot' => ['weight', '1.250,5', '1250.5'];
        yield 'a unit is not a number' => ['weight', '12.1 кг', null];
        yield 'option by its code' => ['fold', '908', '908'];
        yield 'option with a stray space and another case' => ['fold', 'book', '908'];
        yield 'option that is not in the list' => ['fold', 'Подвійна', null];
        yield 'text keeps its words' => ['note', '  Made  of OAK. ', 'made of oak'];
    }

    #[Test]
    #[DataProvider('values')]
    public function a_stated_value_becomes_the_value_the_field_keeps(string $field, string $stated, ?string $kept): void
    {
        $fields = [
            'weight' => new AttributeField('weight', 'Вага, кг', 'decimal'),
            'fold' => new AttributeField('fold', 'Складання', 'select', options: ['908' => 'Book ', '909' => 'Umbrella']),
            'note' => new AttributeField('note', 'Примітка', 'text'),
        ];

        $this->assertSame($kept, (new ValueMatcher)->match($fields[$field], $stated));
    }

    #[Test]
    public function a_list_of_countries_is_matched_in_any_language(): void
    {
        if (! class_exists(\Locale::class)) {
            $this->markTestSkipped('The intl extension is not installed.');
        }
        $field = new AttributeField('country', 'Країна', 'select', options: ['616' => 'Poland', '276' => 'Germany', '156' => 'China']);
        $matcher = new ValueMatcher;

        $this->assertSame(['616', '276', '156', '616', null], array_map(
            static fn (string $stated): ?string => $matcher->match($field, $stated),
            ['Польща', 'Німеччина', 'Китай', 'Polska', 'Атлантида'],
        ));
    }

    /** @return array{field: string, value: string, url: string, quote: string} */
    private static function seen(string $field, string $value, string $url, ?string $quote = null): array
    {
        return ['field' => $field, 'value' => $value, 'url' => $url, 'quote' => $quote ?? $value];
    }

    /**
     * Every page was read and carries the quotes given for it, unless a test says otherwise.
     *
     * @param  list<array{field: string, value: string, url: string, quote: string}>  $observations
     * @return array<string, string>
     */
    private static function pages(array $observations): array
    {
        $pages = [];
        foreach ($observations as $observation) {
            $pages[$observation['url']] = ($pages[$observation['url']] ?? '').' | '.$observation['quote'];
        }

        return $pages;
    }

    /** @return list<AttributeField> */
    private static function numbers(string ...$codes): array
    {
        return array_map(static fn (string $code): AttributeField => new AttributeField($code, strtoupper($code), 'decimal'), $codes);
    }

    #[Test]
    public function two_sites_confirm_one_site_does_not_and_two_supported_values_are_a_dispute(): void
    {
        $fields = [...self::numbers('a', 'b', 'c', 'd'), new AttributeField('e', 'E', 'select', options: ['1' => 'Yes', '2' => 'No']), ...self::numbers('f')];
        $observations = [
            self::seen('a', '7', 'https://one.example/x'), self::seen('a', '7,0', 'https://www.two.example/y'), self::seen('a', '8', 'https://three.example/z'),
            // Two pages, a language version and a mobile version of one shop are one site.
            self::seen('b', '5', 'https://one.example/x'), self::seen('b', '5', 'https://uk.one.example/other'), self::seen('b', '5', 'https://m.one.example/x'),
            self::seen('c', '1', 'https://one.example/x'), self::seen('c', '2', 'https://two.example/y'),
            self::seen('e', 'Maybe', 'https://one.example/x'),
            // Two sites against two sites: a majority of one more site would not decide it either.
            self::seen('f', '3', 'https://one.example/x'), self::seen('f', '3', 'https://two.example/y'),
            self::seen('f', '4', 'https://three.example/z'), self::seen('f', '4', 'https://four.example/z'), self::seen('f', '4', 'https://five.example/z'),
        ];

        $findings = (new AttributeConsensus(new ValueMatcher))->decide($fields, $observations, self::pages($observations));

        $this->assertSame(
            ['a' => AttributeFinding::CONFIRMED, 'b' => AttributeFinding::SINGLE, 'c' => AttributeFinding::CONFLICT, 'd' => AttributeFinding::MISSING, 'e' => AttributeFinding::MISSING, 'f' => AttributeFinding::CONFLICT],
            array_map(static fn (AttributeFinding $finding): string => $finding->status, $findings),
        );
        $this->assertSame(['7', '5', null], [$findings['a']->value, $findings['b']->value, $findings['c']->value]);
        $this->assertSame(['one.example'], $findings['b']->candidates[0]['sites']);
        // Nothing a page stated is lost: what the list cannot take is reported with its reason.
        $this->assertSame([['value' => 'Maybe', 'url' => 'https://one.example/x', 'quote' => 'Maybe', 'reason' => 'not_in_list']], $findings['e']->unusable);
    }

    #[Test]
    public function a_site_is_a_registered_domain(): void
    {
        $this->assertSame(
            ['shop.example', 'shop.example', 'one.co.uk', 'two.co.uk', 'toys.in.ua', 'seller.github.io'],
            array_map(AttributeConsensus::site(...), [
                'https://www.shop.example/a', 'https://de.shop.example/b', 'https://one.co.uk/', 'https://www.two.co.uk/', 'https://toys.in.ua/p/1', 'https://seller.github.io/x',
            ]),
        );
    }

    /** @return iterable<string, array{string, string, string, string}> the value, the quote, the text of the page, the proof */
    public static function proofs(): iterable
    {
        yield 'the quote is on the page and carries the number' => ['7', 'Weight: 7 kg', 'Weight: 7 kg', 'verified'];
        yield 'another unit of the same measure' => ['7', 'Вага 7000 г', 'Вага 7000 г', 'verified'];
        yield 'thousands in the quote' => ['22999', 'Ціна 22 999,00 грн', 'Ціна 22 999,00 грн', 'verified'];
        yield 'thousands with a comma' => ['1800', 'Capacity: 1,800 mAh', 'Capacity: 1,800 mAh', 'verified'];
        yield 'thousands with a dot' => ['1800', 'Ємність 1.800 мАг', 'Ємність 1.800 мАг', 'verified'];
        yield 'a decimal written the same way' => ['1.8', 'Вага 1,800 кг', 'Вага 1,800 кг', 'verified'];
        yield 'a fraction sign' => ['1.5', 'Width 1½ in', 'Width 1½ in', 'verified'];
        yield 'the model read 17 where the page says 7' => ['17', 'Weight: 7 kg', 'Weight: 7 kg', 'value_not_in_quote'];
        yield 'words without the number' => ['0', 'від народження', 'від народження', 'value_not_in_quote'];
        yield 'the quote is not on the page' => ['7', 'Weight: 7 kg', 'Weight: 9 kg', 'quote_not_on_page'];
        yield 'the page was not read' => ['7', 'Weight: 7 kg', '', 'page_not_read'];
        yield 'no quote' => ['7', '', 'Weight: 7 kg', 'no_quote'];
    }

    #[Test]
    #[DataProvider('proofs')]
    public function only_a_proven_observation_counts_also_from_the_manufacturer(string $value, string $quote, string $page, string $proof): void
    {
        $finding = (new AttributeConsensus(new ValueMatcher))->decide(
            self::numbers('a'),
            [self::seen('a', $value, 'https://nordo.example/x', $quote), self::seen('a', $value, 'https://shop.example/x', $quote)],
            ['https://nordo.example/x' => $page, 'https://shop.example/x' => $page],
            ['nordo.example'],
        )['a'];

        $this->assertSame([$proof, $proof], array_column($finding->candidates[0]['sources'], 'proof'));
        $this->assertSame($proof === 'verified' ? AttributeFinding::CONFIRMED : AttributeFinding::MISSING, $finding->status);
    }

    #[Test]
    public function the_manufacturer_alone_confirms_until_two_sites_say_otherwise(): void
    {
        $consensus = new AttributeConsensus(new ValueMatcher);

        $this->assertTrue(AttributeConsensus::isOfBrand('https://www.nordo-home.example/t/140', 'Nordo Home'));
        $this->assertFalse(AttributeConsensus::isOfBrand('https://shop.example/nordo-home/140', 'Nordo Home'));
        $this->assertFalse(AttributeConsensus::isOfBrand('https://shop.example/x', null));

        $alone = [self::seen('a', '7', 'https://nordo.example/x')];
        $finding = $consensus->decide(self::numbers('a'), $alone, self::pages($alone), ['nordo.example'])['a'];
        $this->assertSame([AttributeFinding::CONFIRMED, '7'], [$finding->status, $finding->value]);
        // The same collected data under the stricter rules, without a new search.
        $this->assertSame(
            [AttributeConsensus::PRIMARY_OR_TWO => AttributeFinding::CONFIRMED, AttributeConsensus::TWO => AttributeFinding::SINGLE, AttributeConsensus::THREE => AttributeFinding::SINGLE],
            array_map(static fn (array $verdict): string => $verdict['status'], $finding->policies),
        );

        $oneShop = [...$alone, self::seen('a', '8', 'https://one.example/x')];
        $this->assertSame('7', $consensus->decide(self::numbers('a'), $oneShop, self::pages($oneShop), ['nordo.example'])['a']->value);

        // Two shops against the manufacturer: another version, or an error of somebody. More sources decide, not a rule.
        $twoShops = [...$oneShop, self::seen('a', '8', 'https://two.example/x')];
        $disputed = $consensus->decide(self::numbers('a'), $twoShops, self::pages($twoShops), ['nordo.example'])['a'];
        $this->assertSame([AttributeFinding::CONFLICT, null], [$disputed->status, $disputed->value]);

        $shop = $consensus->decide(self::numbers('a'), [self::seen('a', '7', 'https://one.example/x')], ['https://one.example/x' => '7'])['a'];
        $this->assertSame(AttributeFinding::SINGLE, $shop->status);
    }
}
