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

    #[Test]
    public function two_sites_confirm_one_site_does_not_and_equal_sides_are_a_conflict(): void
    {
        $fields = [
            new AttributeField('a', 'A', 'decimal'), new AttributeField('b', 'B', 'decimal'),
            new AttributeField('c', 'C', 'decimal'), new AttributeField('d', 'D', 'decimal'),
            new AttributeField('e', 'E', 'select', options: ['1' => 'Yes', '2' => 'No']),
        ];
        $seen = static fn (string $field, string $value, string $url): array => ['field' => $field, 'value' => $value, 'url' => $url, 'quote' => $value];

        $findings = (new AttributeConsensus(new ValueMatcher))->decide($fields, [
            $seen('a', '7', 'https://one.example/x'), $seen('a', '7,0', 'https://www.two.example/y'), $seen('a', '8', 'https://three.example/z'),
            // Two pages of one shop are one site.
            $seen('b', '5', 'https://one.example/x'), $seen('b', '5', 'https://www.one.example/other'),
            $seen('c', '1', 'https://one.example/x'), $seen('c', '2', 'https://two.example/y'),
            $seen('e', 'Maybe', 'https://one.example/x'),
        ]);

        $this->assertSame(
            ['a' => AttributeFinding::CONFIRMED, 'b' => AttributeFinding::SINGLE, 'c' => AttributeFinding::CONFLICT, 'd' => AttributeFinding::MISSING, 'e' => AttributeFinding::MISSING],
            array_map(static fn (AttributeFinding $finding): string => $finding->status, $findings),
        );
        $this->assertSame(['7', '5', null], [$findings['a']->value, $findings['b']->value, $findings['c']->value]);
        // Nothing a page stated is lost: what the list cannot take is reported with its reason.
        $this->assertSame([['value' => 'Maybe', 'url' => 'https://one.example/x', 'quote' => 'Maybe', 'reason' => 'not_in_list']], $findings['e']->unusable);
    }

    #[Test]
    public function words_that_are_not_on_the_page_confirm_nothing(): void
    {
        $seen = static fn (string $value, string $url, string $quote): array => ['field' => 'a', 'value' => $value, 'url' => $url, 'quote' => $quote];
        $pages = ['https://one.example/x' => 'Weight: 20', 'https://two.example/y' => 'Weight: 20'];
        $consensus = new AttributeConsensus(new ValueMatcher);
        $field = [new AttributeField('a', 'A', 'decimal')];

        $invented = $consensus->decide($field, [$seen('15', 'https://one.example/x', 'Weight: 15'), $seen('15', 'https://two.example/y', 'Weight: 15')], $pages)['a'];
        $this->assertSame([AttributeFinding::MISSING, null], [$invented->status, $invented->value]);
        $this->assertCount(2, $invented->candidates[0]['sources']);

        $real = $consensus->decide($field, [$seen('20', 'https://one.example/x', 'weight:  20'), $seen('20', 'https://two.example/y', 'Weight: 20'), $seen('15', 'https://two.example/y', 'Weight: 15')], $pages)['a'];
        $this->assertSame([AttributeFinding::CONFIRMED, '20'], [$real->status, $real->value]);
    }

    #[Test]
    public function the_manufacturer_alone_confirms_and_a_shop_called_so_does_not(): void
    {
        $seen = static fn (string $value, string $url): array => ['field' => 'a', 'value' => $value, 'url' => $url, 'quote' => $value];
        $consensus = new AttributeConsensus(new ValueMatcher);
        $field = [new AttributeField('a', 'A', 'decimal')];

        $this->assertTrue(AttributeConsensus::isOfBrand('https://www.nordo-home.example/t/140', 'Nordo Home'));
        $this->assertFalse(AttributeConsensus::isOfBrand('https://shop.example/nordo-home/140', 'Nordo Home'));
        $this->assertFalse(AttributeConsensus::isOfBrand('https://shop.example/x', null));

        $alone = $consensus->decide($field, [$seen('7', 'https://nordo.example/x')], makers: ['nordo.example'])['a'];
        $this->assertSame([AttributeFinding::CONFIRMED, '7'], [$alone->status, $alone->value]);

        // The manufacturer outweighs one shop; two shops against the manufacturer are reported, the manufacturer still decides.
        $against = $consensus->decide($field, [$seen('7', 'https://nordo.example/x'), $seen('8', 'https://one.example/x'), $seen('8', 'https://two.example/x')], makers: ['nordo.example'])['a'];
        $this->assertSame([AttributeFinding::CONFIRMED, '7', '8'], [$against->status, $against->value, $against->candidates[1]['value']]);

        $shop = $consensus->decide($field, [$seen('7', 'https://one.example/x')])['a'];
        $this->assertSame(AttributeFinding::SINGLE, $shop->status);
    }
}
