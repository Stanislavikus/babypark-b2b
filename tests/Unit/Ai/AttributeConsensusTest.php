<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Attributes\AttributeConsensus;
use App\Services\Ai\Attributes\AttributeField;
use App\Services\Ai\Attributes\AttributeFinding;
use App\Services\Ai\Attributes\ValueMatcher;
use App\Support\Fields\MeasureUnits;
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
        $list = static fn (string $code): AttributeField => new AttributeField($code, strtoupper($code), 'select', options: ['1' => 'Yes', '2' => 'No']);
        $fields = [...self::numbers('a', 'b', 'c', 'd'), $list('e'), $list('f'), $list('g')];
        $observations = [
            self::seen('a', '7', 'https://one.example/x'), self::seen('a', '7,0', 'https://www.two.example/y'),
            // Two pages, a language version and a mobile version of one shop are one site.
            self::seen('b', '5', 'https://one.example/x'), self::seen('b', '5', 'https://uk.one.example/other'), self::seen('b', '5', 'https://m.one.example/x'),
            self::seen('c', '1', 'https://one.example/x'), self::seen('c', '2', 'https://two.example/y'),
            self::seen('e', 'Maybe', 'https://one.example/x'),
            // Two sites against two sites: a majority of one more site would not decide it either.
            self::seen('f', 'Yes', 'https://one.example/x'), self::seen('f', 'Yes', 'https://two.example/y'),
            self::seen('f', 'No', 'https://three.example/z'), self::seen('f', 'No', 'https://four.example/z'), self::seen('f', 'No', 'https://five.example/z'),
            // For a list one shop against two does not change the value.
            self::seen('g', 'Yes', 'https://one.example/x'), self::seen('g', 'Yes', 'https://two.example/y'), self::seen('g', 'No', 'https://three.example/z'),
        ];

        $findings = (new AttributeConsensus(new ValueMatcher))->decide($fields, $observations, self::pages($observations));

        $this->assertSame(
            ['a' => AttributeFinding::CONFIRMED, 'b' => AttributeFinding::SINGLE, 'c' => AttributeFinding::CONFLICT, 'd' => AttributeFinding::MISSING, 'e' => AttributeFinding::MISSING, 'f' => AttributeFinding::CONFLICT, 'g' => AttributeFinding::CONFIRMED],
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
        yield 'thousands in the quote' => ['22999', 'Ціна 22 999,00 грн', 'Ціна 22 999,00 грн', 'verified'];
        yield 'thousands with a comma' => ['1800', 'Capacity: 1,800 mAh', 'Capacity: 1,800 mAh', 'verified'];
        yield 'thousands with a dot' => ['1800', 'Ємність 1.800 мАг', 'Ємність 1.800 мАг', 'verified'];
        yield 'a decimal written the same way' => ['1.8', 'Вага 1,800 кг', 'Вага 1,800 кг', 'verified'];
        yield 'a fraction sign' => ['1.5', 'Width 1½ in', 'Width 1½ in', 'verified'];
        yield 'the model read 17 where the page says 7' => ['17', 'Weight: 7 kg', 'Weight: 7 kg', 'value_not_in_quote'];
        yield 'words without the number' => ['2', 'для двох', 'для двох', 'value_not_in_quote'];
        yield 'zero said in words' => ['0', 'від народження', 'від народження', 'verified'];
        yield 'both units side by side' => ['22', '22 kg / 50 pounds', '22 kg / 50 pounds', 'verified'];
        yield 'a line with one word dropped' => ['7', 'the whole frame with its seat and wheels weighs only 7 kg', 'the whole folding frame with its seat and wheels weighs only 7 kg', 'verified'];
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
            ['https://nordo.example/x'],
        )['a'];

        $this->assertSame([$proof, $proof], array_column($finding->candidates[0]['sources'], 'proof'));
        $this->assertSame($proof === 'verified' ? AttributeFinding::CONFIRMED : AttributeFinding::MISSING, $finding->status);
    }

    #[Test]
    public function the_manufacturer_alone_confirms_until_two_sites_say_otherwise(): void
    {
        $consensus = new AttributeConsensus(new ValueMatcher);

        $alone = [self::seen('a', '7', 'https://nordo.example/x')];
        $finding = $consensus->decide(self::numbers('a'), $alone, self::pages($alone), ['https://nordo.example/x'])['a'];
        $this->assertSame([AttributeFinding::CONFIRMED, '7'], [$finding->status, $finding->value]);
        // The same collected data under the stricter rules, without a new search.
        $this->assertSame(
            [AttributeConsensus::PRIMARY_OR_TWO => AttributeFinding::CONFIRMED, AttributeConsensus::TWO => AttributeFinding::SINGLE, AttributeConsensus::THREE => AttributeFinding::SINGLE],
            array_map(static fn (array $verdict): string => $verdict['status'], $finding->policies),
        );

        // One shop against the manufacturer changes nothing in a list; for numbers see ADR-124.
        $list = [new AttributeField('a', 'A', 'select', options: ['7' => 'Steel', '8' => 'Wood'])];
        $oneShop = [...$alone, self::seen('a', '8', 'https://one.example/x')];
        $this->assertSame('7', $consensus->decide($list, $oneShop, self::pages($oneShop), ['https://nordo.example/x'])['a']->value);

        // Two shops against the manufacturer: another version, or an error of somebody. More sources decide, not a rule.
        $twoShops = [...$oneShop, self::seen('a', '8', 'https://two.example/x')];
        $disputed = $consensus->decide($list, $twoShops, self::pages($twoShops), ['https://nordo.example/x'])['a'];
        $this->assertSame([AttributeFinding::CONFLICT, null], [$disputed->status, $disputed->value]);

        $shop = $consensus->decide(self::numbers('a'), [self::seen('a', '7', 'https://one.example/x')], ['https://one.example/x' => '7'])['a'];
        $this->assertSame(AttributeFinding::SINGLE, $shop->status);
    }

    #[Test]
    public function the_level_says_how_well_the_choice_of_the_second_model_is_proven(): void
    {
        $consensus = new AttributeConsensus(new ValueMatcher);
        $fields = self::numbers('two', 'one', 'maker', 'against', 'disputed', 'rounded', 'extract', 'none');
        $pages = ['https://nordo.example/x' => 'Weight: 7 kg', 'https://a.example/x' => 'Weight: 7 kg 9 kg 7.1 kg', 'https://b.example/x' => 'Weight: 7 kg 9 kg'];
        $findings = $consensus->decide($fields, [
            self::seen('two', '7', 'https://a.example/x', '7 kg'), self::seen('two', '7', 'https://b.example/x', '7 kg'),
            self::seen('one', '7', 'https://a.example/x', '7 kg'),
            self::seen('maker', '7', 'https://nordo.example/x', '7 kg'), self::seen('against', '7', 'https://nordo.example/x', '7 kg'), self::seen('against', '9', 'https://a.example/x', '9 kg'),
            self::seen('disputed', '7', 'https://a.example/x', '7 kg'), self::seen('disputed', '9', 'https://b.example/x', '9 kg'),
            self::seen('rounded', '7.1', 'https://a.example/x', '7.1 kg'), self::seen('rounded', '7', 'https://b.example/x', '7 kg'),
            self::seen('extract', '7', 'https://closed.example/x', '7 kg'),
        ], $pages, ['https://nordo.example/x'], ['https://closed.example/x' => 'Weight 7 kg']);

        $chosen = $consensus->withChoice($fields, $findings, ['two' => '7', 'one' => '7', 'maker' => '7', 'against' => '7', 'disputed' => '7', 'rounded' => '7.1', 'extract' => '7']);

        $this->assertSame(
            ['two' => 'two_sites', 'one' => 'one_site', 'maker' => 'manufacturer', 'against' => 'disputed', 'disputed' => 'disputed', 'rounded' => 'disputed', 'extract' => 'extract', 'none' => 'none'],
            array_map(static fn (AttributeFinding $finding): string => $finding->level->value, $chosen),
        );
        // The compared rules see the level; the status stays under the rule in force.
        $this->assertSame(['confirmed', 'missing'], [$chosen['one']->policies['undisputed']['status'] ?? null, $chosen['extract']->status]);
        $this->assertSame(['single', 'single'], [$chosen['one']->status, $chosen['one']->policies['chosen_and_two']['status']]);
        $this->assertNotSame('confirmed', $chosen['disputed']->policies['undisputed']['status']);
    }

    #[Test]
    public function different_proven_numbers_confirm_none_of_them(): void
    {
        $many = [self::seen('a', '15', 'https://one.example/x'), self::seen('a', '15', 'https://two.example/x'), self::seen('a', '15', 'https://three.example/x')];
        $verdict = static function (array $seen, array $makers = [], ?array $pages = null): array {
            $finding = (new AttributeConsensus(new ValueMatcher))->decide(self::numbers('a'), $seen, $pages ?? self::pages($seen), $makers)['a'];

            return [$finding->status, $finding->value];
        };

        $this->assertSame([AttributeFinding::CONFIRMED, '15'], $verdict($many));
        foreach (['22', '15.2'] as $other) {
            $seen = [...$many, self::seen('a', $other, 'https://four.example/x')];
            $this->assertSame([AttributeFinding::CONFLICT, null], $verdict($seen), $other);
            $this->assertSame([AttributeFinding::CONFLICT, null], $verdict($seen, ['https://one.example/x']), $other);
        }
        // A number that is not on its page proves nothing, so it disputes nothing either.
        $this->assertSame([AttributeFinding::CONFIRMED, '15'], $verdict($seen, [], ['https://four.example/x' => 'nothing here'] + self::pages($many)));
    }

    /** @return iterable<string, array{string, string, string, bool}> the name of the field, the number, the quote, whether it proves it */
    public static function quotes(): iterable
    {
        yield 'as written' => ['Вага, кг', '7', 'Вага 7 кг', true];
        yield 'grams' => ['Вага, кг', '7', 'Вага 7000 г', true];
        yield 'another measure' => ['Вага, кг', '7', 'ширина 70 см', false];
        yield 'another measure, same number' => ['Вага, кг', '7', 'ширина 7 см', false];
        yield 'ten times as much' => ['Вага, кг', '7', 'навантаження 70 кг', false];
        yield 'millimetres for kilograms' => ['Вага, кг', '7', 'довжина 7000 мм', false];
        yield 'no unit at all' => ['Вага, кг', '7', 'Вага: 7', true];
        yield 'no unit and ten times as much' => ['Вага, кг', '7', 'Вага: 70', false];
        yield 'unit before the number' => ['Вага, кг', '7', 'Weight (g): 7000', true];
        yield 'another unit before the number' => ['Вага, кг', '7', 'Weight (g): 7', false];
        yield 'one unit for a size' => ['Ширина, см', '65', '650 x 500 x 300 мм', true];
        yield 'one unit before a size' => ['Ширина, см', '50', 'Розмір, мм: 650 x 500 x 300', true];
        yield 'a size in another unit' => ['Ширина, см', '65', '65 x 50 x 30 мм', false];
        yield 'a range' => ['Вага, кг', '9', 'від 9 до 18 кг', true];
        yield 'a range in English' => ['Зріст, см', '40', 'from 40 to 83 cm in height', true];
        yield 'pounds are rounded' => ['Вага, кг', '22.7', 'up to 50 lbs', true];
        yield 'pounds are no kilograms' => ['Вага, кг', '50', 'up to 50 lbs', false];
        yield 'pounds asked for' => ['Max weight, lb', '50', 'up to 50 lb', true];
        yield 'grams are not rounded' => ['Вага, кг', '7', '7050 г', false];
        yield 'years' => ['Вік, міс.', '36', 'до 3 років', true];
        yield 'months in Italian' => ['Вік, років', '1.25', 'fino a 15 mesi', true];
        yield 'kilograms in French' => ['Ширина, см', '7', '7 kilogrammes', false];
        yield 'both units side by side' => ['Вага, кг', '15', 'вага 15 кг, 33 фунти', true];
        yield 'inches for a name without a unit' => ['Розмір колеса', '12', 'wheels 12"', true];
        yield 'inches are no centimetres' => ['Width (cm)', '24', 'width 24 inches', false];
        yield 'inches brought to centimetres' => ['Width (cm)', '61', 'width 24 inches', true];
        yield 'a preposition' => ['Кількість режимів', '2', '2 in 1', true];
        yield 'a preposition of one letter' => ['Кількість коліс', '4', '4 в комплекті', true];
        yield 'power of another trade' => ['Потужність, Вт', '1500', '1,5 кВт', true];
        yield 'voltage is no power' => ['Потужність, Вт', '220', '220 В', false];
        yield 'a charge' => ['Ємність акумулятора, мАг', '5000', '5 Ah', true];
    }

    #[Test]
    #[DataProvider('quotes')]
    public function a_quote_proves_a_number_only_in_a_unit_of_the_same_measure(string $label, string $number, string $quote, bool $isProof): void
    {
        $field = new AttributeField('x', $label, 'decimal', unit: MeasureUnits::fromLabels(['uk' => $label]));

        $this->assertSame($isProof, (new ValueMatcher)->numberIsIn($field, $number, $quote));
    }

    #[Test]
    public function the_tolerance_of_the_field_makes_close_numbers_one_value(): void
    {
        $seen = [self::seen('a', '7', 'https://one.example/x'), self::seen('a', '7.1', 'https://two.example/x')];
        $finding = static function (float $tolerance) use ($seen): AttributeFinding {
            $fields = [new AttributeField('a', 'A', 'decimal', tolerance: $tolerance)];
            $consensus = new AttributeConsensus(new ValueMatcher);

            return $consensus->withChoice($fields, $consensus->decide($fields, $seen, self::pages($seen)), ['a' => '7'])['a'];
        };

        $this->assertSame([AttributeFinding::CONFIRMED, '7', 'two_sites'], [$finding(2.0)->status, $finding(2.0)->value, $finding(2.0)->level->value]);
        $this->assertSame([AttributeFinding::CONFLICT, null, 'disputed'], [$finding(1.0)->status, $finding(1.0)->value, $finding(1.0)->level->value]);
    }

    #[Test]
    public function an_option_with_fewer_details_does_not_contradict_but_another_number_does(): void
    {
        $matcher = new ValueMatcher;
        $field = new AttributeField('x', 'X', 'select', options: ['a' => 'Hook', 'b' => 'Hook with a lock', 'c' => 'Group 0', 'd' => 'Group 0+', 'e' => 'Group 0 1']);

        $this->assertTrue($matcher->agree($field, 'a', 'b'));
        $this->assertFalse($matcher->agree($field, 'c', 'd'));
        $this->assertFalse($matcher->agree($field, 'c', 'e'));
    }
}
