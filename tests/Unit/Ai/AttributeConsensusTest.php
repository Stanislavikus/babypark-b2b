<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Attributes\AttributeConsensus;
use App\Services\Ai\Attributes\AttributeField;
use App\Services\Ai\Attributes\AttributeFinding;
use App\Services\Ai\Attributes\EvidenceLevel;
use App\Services\Ai\Attributes\EvidenceReader;
use App\Services\Ai\Attributes\FeatureMemory;
use App\Services\Ai\Attributes\MeasuredPart;
use App\Services\Ai\Attributes\ProofRules;
use App\Services\Ai\Attributes\ValueMatcher;
use App\Support\Fields\MeasureUnits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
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
        yield 'a code of an option is not its name' => ['fold', '908', null];
        yield 'a name that is the code of another option' => ['wheels', '4', '3'];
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
            'wheels' => new AttributeField('wheels', 'Кількість коліс', 'select', options: ['3' => '4', '4' => '6']),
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
        yield 'thousands with a comma' => ['1800', 'Capacity: 1,800 mAh', 'Capacity: 1,800 mAh', 'value_not_in_quote'];
        yield 'thousands with a dot' => ['1800', 'Ємність 1.800 мАг', 'Ємність 1.800 мАг', 'value_not_in_quote'];
        yield 'a decimal written the same way' => ['1.8', 'Вага 1,800 кг', 'Вага 1,800 кг, ширина 7,5 см', 'verified'];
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

    /** @return iterable<string, array{AttributeField, list<array{string, string}>, ?string, EvidenceLevel}> the field, what each site states, the value, the level */
    public static function supported(): iterable
    {
        $number = new AttributeField('a', 'A', 'decimal');
        $list = new AttributeField('a', 'A', 'select', options: ['1' => 'Hook', '2' => 'Hook and lock', '3' => 'Rope', '4' => 'Hook 2']);
        $sites = static fn (array $votes): array => array_merge(...array_map(
            static fn (string $value, int $times): array => array_map(static fn (int $i): array => [$value, "https://s{$value[0]}{$i}-".md5($value).'.example/x'], range(1, $times)),
            array_map(strval(...), array_keys($votes)), array_values($votes),
        ));
        yield 'three sites against two' => [$list, $sites(['Hook' => 3, 'Rope' => 2]), '1', EvidenceLevel::MostSites];
        yield 'three numbers against two are only offered' => [$number, $sites(['7' => 3, '9' => 2]), null, EvidenceLevel::None, '7'];
        yield 'two sites against two that differ' => [$number, $sites(['7' => 2, '8' => 1, '9' => 1]), null, EvidenceLevel::None];
        yield 'two sites against two' => [$number, $sites(['7' => 2, '9' => 2]), null, EvidenceLevel::None];
        yield 'one site, nobody else' => [$number, $sites(['7' => 1]), '7', EvidenceLevel::OneSite];
        yield 'two sites, nobody else' => [$number, $sites(['7' => 2]), '7', EvidenceLevel::TwoSites];
        yield 'the manufacturer against three shops' => [$list, [['Rope', 'https://nordo.example/x'], ...$sites(['Hook' => 3])], '3', EvidenceLevel::Manufacturer];
        yield 'the number of the manufacturer is only offered' => [$number, [['5', 'https://nordo.example/x'], ...$sites(['7' => 3])], null, EvidenceLevel::None, '5'];
        yield 'the manufacturer states two numbers' => [$number, [['5', 'https://nordo.example/x'], ['6', 'https://nordo.example/x'], ...$sites(['7' => 3])], null, EvidenceLevel::None];
        yield 'different numbers about safety' => [new AttributeField('a', 'A', 'decimal', safety: true), $sites(['7' => 6, '9' => 1]), null, EvidenceLevel::None];
        yield 'the manufacturer against a shop about safety' => [new AttributeField('a', 'A', 'decimal', safety: true), [['5', 'https://nordo.example/x'], ...$sites(['7' => 1])], null, EvidenceLevel::None];
        yield 'one number about safety' => [new AttributeField('a', 'A', 'decimal', safety: true), $sites(['7' => 2]), '7', EvidenceLevel::TwoSites];
        yield 'more details are no denial' => [$list, $sites(['Hook' => 2, 'Hook and lock' => 2, 'Rope' => 1]), '2', EvidenceLevel::MostSites];
        yield 'one shop does not make a detail' => [$list, $sites(['Hook' => 1, 'Hook and lock' => 1]), null, EvidenceLevel::None];
        yield 'a number is another value and no detail' => [$list, $sites(['Hook' => 2, 'Hook 2' => 2]), null, EvidenceLevel::None];
        yield 'nothing' => [$list, [], null, EvidenceLevel::None];
    }

    /** @param list<array{string, string}> $stated */
    #[Test]
    #[DataProvider('supported')]
    public function the_best_supported_value_is_taken_when_this_rule_is_in_force(AttributeField $field, array $stated, ?string $value, EvidenceLevel $level, ?string $offered = null): void
    {
        $observations = array_map(static fn (array $one): array => self::seen('a', $one[0], $one[1]), $stated);
        $consensus = new AttributeConsensus(new ValueMatcher);

        $finding = $consensus->decide([$field], $observations, self::pages($observations), ['https://nordo.example/x'], rule: AttributeConsensus::BEST_SUPPORTED)['a'];
        $this->assertSame([$value, $level], [$finding->value, $finding->level]);
        // The second model does not overrule what the rule has taken.
        $this->assertSame($value ?? ($field->safety ? null : '9'), $consensus->withChoice([$field], ['a' => $finding], ['a' => '9'])['a']->chosen);
        // Beside the rule in force it is only counted.
        $counted = $consensus->decide([$field], $observations, self::pages($observations), ['https://nordo.example/x'])['a'];
        $this->assertSame([$value ?? $offered, EvidenceLevel::None], [$counted->policies[AttributeConsensus::BEST_SUPPORTED]['value'], $counted->level]);
    }

    #[Test]
    public function a_site_that_contradicts_itself_disputes_nothing_under_its_own_rule(): void
    {
        $consensus = new AttributeConsensus(new ValueMatcher);
        $take = static function (array $stated, string $rule, bool $safety = false) use ($consensus): ?string {
            $observations = array_map(static fn (array $one): array => self::seen('a', $one[0], "https://{$one[1]}.example/x"), $stated);

            return $consensus->decide([new AttributeField('a', 'A', 'decimal', safety: $safety)], $observations, self::pages($observations), rule: $rule)['a']->value;
        };
        $said = [['75', 'one'], ['75', 'two'], ['75', 'three'], ['105', 'three']];

        $this->assertSame(['75', null, null], [$take($said, AttributeConsensus::CLEAR_SITES), $take($said, AttributeConsensus::BEST_SUPPORTED), $take($said, AttributeConsensus::PRIMARY_OR_TWO)]);
        $this->assertNull($take($said, AttributeConsensus::CLEAR_SITES, safety: true));
        // One site is too few, and a site that says only the other number is a dispute as before.
        $this->assertNull($take([['75', 'one'], ['75', 'three'], ['105', 'three']], AttributeConsensus::CLEAR_SITES));
        $this->assertNull($take([...$said, ['105', 'four']], AttributeConsensus::CLEAR_SITES));
    }

    #[Test]
    public function what_enough_sites_do_not_mention_is_offered_as_no(): void
    {
        $answers = ['1' => 'Так', '2' => 'Ні'];
        $fields = [
            new AttributeField('often', 'Often', 'select', options: $answers), new AttributeField('rarely', 'Rarely', 'select', options: $answers),
            new AttributeField('safety', 'Safety', 'select', options: $answers, safety: true), new AttributeField('named', 'Named', 'select', options: $answers), ...self::numbers('size'),
        ];
        $observations = array_map(static fn (int $i): array => self::seen('size', '7', "https://shop{$i}.example/x"), range(1, 5));
        $consensus = new AttributeConsensus(new ValueMatcher);
        $unproven = self::seen('named', 'Так', 'https://shop1.example/x', 'words that are not on the page');
        $findings = $consensus->decide($fields, [...$observations, $unproven], self::pages($observations), rule: AttributeConsensus::BEST_SUPPORTED);

        $findings = $consensus->withSilence($fields, $findings, ['often' => 0.5, 'rarely' => 0.2, 'safety' => 0.9, 'named' => 0.9]);

        $this->assertSame(['often' => '2', 'rarely' => null, 'safety' => null, 'named' => null], array_map(static fn (AttributeFinding $finding): ?string => $finding->chosen, array_slice($findings, 0, 4)));
        $this->assertSame([EvidenceLevel::NotMentioned, AttributeFinding::SINGLE, null], [$findings['often']->level, $findings['often']->status, $findings['often']->value], 'Silence proves nothing.');
        $this->assertSame('7', $findings['size']->value);
    }

    #[Test]
    public function one_site_is_enough_only_where_single_sites_have_proved_right(): void
    {
        $fields = [...self::numbers('right', 'wrong', 'unknown'), new AttributeField('safety', 'A', 'decimal', safety: true), ...self::numbers('two')];
        $observations = [...array_map(static fn (AttributeField $field): array => self::seen($field->code, '7', 'https://one.example/x'), $fields), self::seen('two', '7', 'https://two.example/x')];
        $consensus = new AttributeConsensus(new ValueMatcher);
        $findings = $consensus->decide($fields, $observations, self::pages($observations), rule: AttributeConsensus::BEST_SUPPORTED);

        $findings = $consensus->withSingleSites($fields, $findings, ['right' => ['7' => 0.98], 'wrong' => ['7' => 0.9, '8' => 1.0], 'safety' => ['7' => 1.0], 'two' => ['7' => 0.5]]);

        $this->assertSame(['right' => '7', 'wrong' => null, 'unknown' => null, 'safety' => null, 'two' => '7'], array_map(static fn (AttributeFinding $finding): ?string => $finding->value, $findings));
        $this->assertSame(['7', AttributeFinding::SINGLE, ['status' => AttributeFinding::SINGLE, 'value' => '7']], [$findings['wrong']->chosen, $findings['wrong']->status, $findings['wrong']->policies[AttributeConsensus::BEST_SUPPORTED]]);
    }

    #[Test]
    public function how_often_one_site_is_right_is_learned_from_what_two_others_agree_on(): void
    {
        $said = static fn (int $product, string $value, string ...$sites): array => ['product' => "p{$product}", 'field' => 'size', 'value' => $value, 'sites' => $sites];
        $this->assertSame([], FeatureMemory::compare([$said(1, '7', ...range('a', 'z'))]), 'Many shops of one product are one case.');

        $rows = array_map(static fn (int $product): array => $said($product, '7', 'a', 'b', 'c'), range(1, 4));
        $this->assertSame([], FeatureMemory::compare($rows));
        // The site with two values is no single word, and an answer given once is not known yet.
        $rows = [...$rows, $said(5, '7', 'a', 'b', 'c', 'e'), $said(5, '8', 'd', 'e')];
        $this->assertSame(['size' => ['7' => 1.0]], FeatureMemory::compare($rows));
        // A product weighs the same with one site that was wrong and with many that were right.
        $this->assertSame(['size' => ['7' => 5 / 6]], FeatureMemory::compare([...$rows, $said(6, '9', 'a', 'b', 'c'), $said(6, '7', 'd')]));
    }

    #[Test]
    #[TestWith(['Вага шасі з люлькою, кг: 13,5', '13.5', false])]
    #[TestWith(['Вага коляски (шасі + люлька), кг : 13,5 кг', '13.5', false])]
    #[TestWith(['Вага: 13,5 кг (з люлькою)', '13.5', false])]
    #[TestWith(['Вага з прогулянковим блоком: 13,1 кг', '13.1', true])]
    #[TestWith(['Вага: з люлькою 13,5 кг, з прогулянковим блоком 13,1 кг', '13.1', true])]
    #[TestWith(['Вага: з люлькою 13,5 кг, з прогулянковим блоком 13,1 кг', '13.5', false])]
    #[TestWith(['Вага: 13,1 кг, з люлькою 13,5 кг', '13.1', true])]
    #[TestWith(['Коляска має люльку. Вага 13,1 кг', '13.1', true])]
    #[TestWith(['Вес с люлькой: 13.5 кг', '13.5', false])]
    public function a_number_beside_words_of_another_measure_is_no_value_of_the_field(string $line, string $number, bool $isProof): void
    {
        $field = static fn (array $words): AttributeField => new AttributeField('weight', 'Вага коляски, кг', 'decimal', unit: 'kg', otherMeasures: $words);

        $this->assertNull((new EvidenceReader)->objection($field([]), $number, $line, $line));
        $this->assertSame($isProof, (new EvidenceReader)->objection($field(['люлька']), $number, $line, $line) === null);
    }

    /** @return array<string, array{string, string, string, bool, 4?: string, 5?: array<string, mixed>}> label, value, line, whether it proves, unit, more */
    public static function meanings(): array
    {
        return [
            'the lower end' => ['Мінімальний зріст, см', '61', 'Child height: 61 - 105 cm', true],
            'the upper end is no lower one' => ['Мінімальний зріст, см', '105', 'Child height: 61 - 105 cm', false],
            'the lower end is no upper one' => ['Maximum height, cm', '61', 'Child height: 61 - 105 cm', false],
            'the upper end' => ['Maximum height, cm', '105', 'Child height: 61 - 105 cm', true],
            'a unit between the ends' => ['Вік_до (міс)', '48', 'Вік: від 6 міс до 48 міс', true, 'month'],
            'the other end with a unit between' => ['Вік_до (міс)', '6', 'Вік: від 6 міс до 48 міс', false, 'month'],
            'units that differ' => ['Вік_від (міс)', '48', '0 Months - 4 years', false, 'month'],
            'only up to' => ['Вага_від (кг)', '18', 'дитина до 18 кг', false, 'kg'],
            'only from' => ['Вага_до (кг)', '9', 'від 9 кг', false, 'kg'],
            'a named maximum' => ['Мінімальна вага, кг', '22', 'Максимальна вага дитини: 22 кг', false],
            'a filter of a shop' => ['Зріст_від (см)', '74', 'Зріст по : 74', false, 'cm'],
            'a number that says nothing of an end' => ['Максимальна вага, кг', '22', 'Вага дитини: 22 кг', true],
            'it may not exceed' => ['Мінімальний зріст, см', '83', 'зріст дитини не повинен перевищувати 83 сантиметри', false],
            'it reaches' => ['Мінімальна вага, кг', '13', 'до досягнення ваги 13 кілограмів', false],
            'a sign' => ['Мінімальна вага, кг', '13', '40 - 83 cm ≤ 13 kg', false],
            'the same end in brackets' => ['Мінімальний зріст, см', '150', 'до 12 років (36 кг/150 см)', false],
            'the same lower end in brackets' => ['Мінімальний зріст, см', '76', 'від 15 місяців (76 см)', true],
            'the upper end of a range in brackets' => ['Мінімальний зріст, см', '150', '3 - 12 років (150 см)', false],
            'a plus' => ['Вік_до (міс)', '0', 'Від якого віку: 0 міс.+', false, 'month'],
            'a name of a group' => ['Максимальна вага, кг', '0', 'Група 0+ (0-13 кг)', false],
            'up to an age' => ['Вік_від (міс)', '48', 'Rear-facing from birth to age 4 years', false, 'month'],
            'a weight from birth' => ['Мінімальна вага, кг', '0', 'Вага дитини: з народження до 18 кг', true],
            'an age is no weight' => ['Мінімальна вага, кг', '0', 'з народження до 4 років', false],
            'without the package' => ['Вага, кг', '12', 'Вага без упаковки: 12 кг', true],
            'without the package, in English' => ['Weight, kg', '12', 'Weight without the packaging: 12 kg', true],
            'without the carrycot' => ['Вага, кг', '9', 'Вага без люльки: 9 кг', true, 'kg', ['otherMeasures' => ['люлька']]],
            'minutes are no minimum' => ['Runtime, min', '60', 'Runtime: up to 60 min', true],
            'minutes in brackets' => ['Час роботи (хв)', '60', 'Час роботи: до 60 хв', true],
            'a minimum in kilograms' => ['Вага, мін', '13', 'Вага: до 13 кг', false, 'kg'],
            'other trades' => ['Мінімальна температура, °C', '50', 'Робоча температура: -20...+50 °C', false],
            'both ends in a name' => ['Мін. та макс. вага, кг', '18', 'від 9 до 18 кг', true],
            'a load is itself a limit' => ['Навантаження, кг', '120', 'до 120 кг', true],
            'a limit another field keeps' => ['Вага коляски, кг', '22', 'Weight: max. 22 kg', false, 'kg', ['endsElsewhere' => ['most']]],
            'a plain value beside that field' => ['Вага коляски, кг', '11.2', 'Weight: 11.2 kg', true, 'kg', ['endsElsewhere' => ['most']]],
            'birth is no greatest age' => ['Вік_до (міс)', '0', 'від народження', false, 'month'],
            'birth with the carrycot, in words' => ['Вік_від (міс)', '0', 'З люлькою від народження', false, 'month', ['otherMeasures' => ['люлька']]],
            'birth with the carrycot, in digits' => ['Вік_від (міс)', '0', 'З люлькою від 0 місяців', false, 'month', ['otherMeasures' => ['люлька']]],
            'birth with the seat' => ['Вік_від (міс)', '0', 'від 6 місяців, з люлькою від 3, у кріслі від народження', true, 'month', ['otherMeasures' => ['люлька']]],
            'folded is another width' => ['Ширина, см', '56', 'Ширина у складеному вигляді: 56 см', false],
            'the field is about folded' => ['Ширина у складеному вигляді, см', '56', 'Ширина у складеному вигляді: 56 см', true],
            'open is no folded width' => ['Ширина у складеному вигляді, см', '65', 'Ширина у розкладеному вигляді: 65 см', false],
            'the heading says folded' => ['Ширина, см', '56', "## Folded dimensions\nWidth: 560 mm", false],
            'the heading says open' => ['Ширина, см', '65', "## Folded dimensions\nWidth: 560 mm\n## Unfolded dimensions\nWidth: 650 mm", true],
            'the package' => ['Вага, кг', '14', 'Вага в упаковці: 14 кг', false],
            'a word of another measure needs all its words' => ['Ширина шасі, см', '60', 'Ширина: 60 см', true, 'cm', ['otherMeasures' => ['ширина сидіння']]],
            'the seat' => ['Ширина шасі, см', '39', 'Ширина сидіння: 39 см', false, 'cm', ['otherMeasures' => ['ширина сидіння']]],
        ];
    }

    /** @param array<string, mixed> $more */
    #[Test]
    #[DataProvider('meanings')]
    public function a_number_proves_only_what_the_page_says_it_is(string $label, string $value, string $text, bool $isProof, ?string $unit = null, array $more = []): void
    {
        $field = new AttributeField('a', $label, 'decimal', ...['unit' => $unit ?? MeasureUnits::fromLabels([$label]), 'safety' => true, ...$more]);
        $lines = explode("\n", $text);

        $this->assertSame($isProof, (new EvidenceReader)->objection($field, $value, end($lines), $text) === null);
    }

    /** @return array<string, array{list<string>, string, string, bool}> options, the value, the words of the page, whether they prove it */
    public static function sidesOfAnOption(): array
    {
        $wheels = ['Air / rubber', 'EVA / plastic', 'Polyurethane'];

        return [
            'one side names the option' => [$wheels, 'EVA / plastic', 'Wheels: EVA foam', true],
            'one side names another option' => [$wheels, 'Polyurethane', 'Wheels: EVA foam', false],
            'two options are named' => [$wheels, 'Polyurethane', 'Wheels: EVA and polyurethane', true],
            'no option is named' => [$wheels, 'Polyurethane', 'Wheels: PU foam', true],
            'a side inside a longer word' => [$wheels, 'Polyurethane', 'Wheels made by Evanson', true],
            'a side of two options names neither' => [['Steel / wood', 'Steel / glass', 'Oak'], 'Oak', 'Table: steel', true],
            'sides without words' => [['110 / 220', '12 / 24'], '110 / 220', 'Voltage 12', true],
        ];
    }

    /** @param list<string> $options */
    #[Test]
    #[DataProvider('sidesOfAnOption')]
    public function a_quote_that_names_a_side_of_another_option_proves_nothing(array $options, string $value, string $quote, bool $isProof): void
    {
        $field = new AttributeField('x', 'X', 'select', options: $options);

        $this->assertSame($isProof, (new EvidenceReader)->objection($field, (string) array_search($value, $options, true), $quote, $quote) === null);
    }

    #[Test]
    public function a_part_in_brackets_is_a_part_and_a_unit_is_not(): void
    {
        $this->assertSame([['Ширина шасі'], []], [MeasuredPart::names(['uk' => 'Ширина (шасі), см'], 'cm', []), MeasuredPart::names(['uk' => 'Ширина (см)'], 'cm', [])]);
    }

    /** @return iterable<string, array{bool|null, bool, string}> */
    public static function doubts(): iterable
    {
        yield 'another number was said' => [true, false, AttributeFinding::CONFLICT];
        yield 'nobody has looked at the words' => [null, false, AttributeFinding::SINGLE];
        yield 'refused words about a number' => [false, false, AttributeFinding::SINGLE];
        yield 'refused words about a feature' => [false, true, AttributeFinding::CONFIRMED];
        yield 'nobody has looked at the words about a feature' => [null, true, AttributeFinding::SINGLE];
    }

    /** «From birth» that failed a check must not leave «6 months» without a contradiction. */
    #[Test]
    #[DataProvider('doubts')]
    public function words_that_prove_nothing_may_still_speak_against(?bool $isSaid, bool $isFeature, string $status): void
    {
        $field = new AttributeField('field', 'Field', 'select', options: $isFeature ? ['1' => 'Book', '2' => 'Umbrella'] : ['1' => '6', '2' => '0']);
        $said = static fn (string $value, string $site, ?bool $isSaid): array => ['field' => 'field', 'value' => $value, 'url' => "https://{$site}.example/p", 'quote' => $value, 'proof' => 'verified', 'is_said' => $isSaid];
        [$own, $other] = array_values($field->options);
        $observations = [$said($own, 'one', true), $said($own, 'two', true), $said($other, 'three', $isSaid), $said($other, 'four', $isSaid)];

        foreach ([AttributeConsensus::PRIMARY_OR_TWO, AttributeConsensus::BEST_SUPPORTED] as $rule) {
            $finding = (new AttributeConsensus(new ValueMatcher))->decide([$field], $observations, rule: $rule)['field'];
            $this->assertSame([$status, $status === AttributeFinding::CONFIRMED ? '1' : null], [$finding->status, $finding->isConfirmed() ? (string) $finding->value : null]);
        }
    }

    /** Values proven before must not be written under new rules: raise ProofRules::VERSION, then put the new code here. */
    #[Test]
    public function a_change_of_the_rules_raises_their_version(): void
    {
        $files = array_map(static fn (string $name): string => dirname(__DIR__, 3)."/app/Services/Ai/Attributes/{$name}.php", ['AttributeConsensus', 'DenialReader', 'EvidenceReader', 'MeasuredPart', 'NumberMeaning', 'ValueMatcher']);
        $code = implode('', array_map(static fn (string $file): string => php_strip_whitespace($file), [...$files, dirname(__DIR__, 3).'/resources/data/number_words.php']));

        $this->assertSame([5, '40a0a5462641'], [ProofRules::VERSION, substr(sha1($code), 0, 12)]);
    }

    /**
     * @param  list<string>  $labels
     * @param  array<string, string>  $stated  value => quote, all from the page of the manufacturer
     */
    #[Test]
    #[DataProvider('limits')]
    public function a_size_of_the_product_is_no_limit_of_what_it_carries(array $labels, string $unit, string $page, array $stated, string $status, ?string $value): void
    {
        $field = new AttributeField('a', $labels[0], 'decimal', unit: $unit, safety: true, limited: MeasuredPart::limited($labels, $unit, ['Автокрісла']));
        $url = 'https://maker.example/x';
        $seen = array_map(static fn (string $number, string $quote): array => ['field' => 'a', 'value' => $number, 'url' => $url, 'quote' => $quote], array_map(strval(...), array_keys($stated)), array_values($stated));
        foreach ([$seen, array_reverse($seen)] as $order) {
            $finding = (new AttributeConsensus(new ValueMatcher))->decide([$field], $order, [$url => $page], [$url], rule: AttributeConsensus::BEST_SUPPORTED)['a'];
            $this->assertSame([$status, $value], [$finding->status, $finding->value]);
        }
    }

    /** @return array<string, array{list<string>, string, string, array<int|string, string>, string, ?string}> */
    public static function limits(): array
    {
        $weight = ['Автокрісла - Вага_до (кг)'];
        $page = "Child weight: up to 21 kg\nChild height: 76 - 125 cm\nWeight: 12 kg\nHeight: 750 mm";

        return [
            'only its own weight is stated' => [$weight, 'kg', 'Weight: 12 kg', ['12' => 'Weight: 12 kg'], AttributeFinding::SINGLE, '12'],
            'its own weight beside the limit' => [$weight, 'kg', $page, ['12' => 'Weight: 12 kg'], AttributeFinding::MISSING, null],
            'both are stated' => [$weight, 'kg', $page, ['21' => 'Child weight: up to 21 kg', '12' => 'Weight: 12 kg'], AttributeFinding::CONFIRMED, '21'],
            'a height in another unit' => [['Автокрісла - Зріст_до (см)'], 'cm', $page, ['125' => 'Child height: 76 - 125 cm', '75' => 'Height: 750 mm'], AttributeFinding::CONFIRMED, '125'],
            'a name that says more stays a question' => [$weight, 'kg', "Child weight: up to 18 kg\nWeight incl. base: 15 kg", ['18' => 'Child weight: up to 18 kg', '15' => 'Weight incl. base: 15 kg'], AttributeFinding::CONFLICT, null],
            'two limits of one name' => [$weight, 'kg', "Child weight: up to 18 kg\nChild weight: 15 kg", ['18' => 'Child weight: up to 18 kg', '15' => 'Child weight: 15 kg'], AttributeFinding::CONFLICT, null],
            'the limit of another thing' => [['Максимальна вага дитини, кг'], 'kg', 'Максимальна вага кошика: до 5 кг', ['5' => 'Максимальна вага кошика: до 5 кг'], AttributeFinding::SINGLE, '5'],
            'a limit that names nothing else' => [['Максимальна вага дитини, кг'], 'kg', 'Макс. вага: 22 кг', ['22' => 'Макс. вага: 22 кг'], AttributeFinding::CONFIRMED, '22'],
            'the field names what is limited' => [['Максимальна вага дитини, кг'], 'kg', "Вага дитини: 22 кг\nВага: 9 кг", ['22' => 'Вага дитини: 22 кг'], AttributeFinding::CONFIRMED, '22'],
            'another trade' => [['Максимальне навантаження полиці, кг'], 'kg', "Навантаження полиці: до 30 кг\nВага: 24 кг", ['30' => 'Навантаження полиці: до 30 кг', '24' => 'Вага: 24 кг'], AttributeFinding::CONFLICT, null],
        ];
    }

    /** @param list<string> $quotes one site each */
    #[Test]
    #[DataProvider('parts')]
    public function a_size_of_a_part_needs_two_sites_that_name_the_part(array $labels, string $unit, string $value, array $quotes, string $status): void
    {
        $field = new AttributeField('a', reset($labels), 'decimal', unit: $unit, part: MeasuredPart::names($labels, $unit, ['Дитячі коляски']));
        $seen = [];
        foreach ($quotes as $i => $quote) {
            preg_match('/=(.*)$/', $quote, $other);
            $seen[] = ['field' => 'a', 'value' => $other[1] ?? $value, 'url' => "https://shop$i.example/x", 'quote' => (string) preg_replace('/=.*$/', '', $quote)];
        }
        $finding = (new AttributeConsensus(new ValueMatcher))->decide([$field], $seen, array_column($seen, 'quote', 'url'), rule: AttributeConsensus::BEST_SUPPORTED)['a'];

        $this->assertSame($status, $finding->status);
        $this->assertSame($status === AttributeFinding::CONFIRMED ? $value : null, $finding->status === AttributeFinding::CONFIRMED ? $finding->value : null);
    }

    /** @return array<string, array{list<string>, string, string, list<string>, string}> */
    public static function parts(): array
    {
        $chassis = ['Коляски - Ширина шасі, см', 'Коляски - Ширина шасси, см', 'Strollers - Chassis width, cm'];

        return [
            'both name it, in two languages' => [$chassis, 'cm', '60', ['Ширина шасі: 60 см', 'Ширина шасси 60 см'], AttributeFinding::CONFIRMED],
            'the line starts with it' => [$chassis, 'cm', '60', ['Шасі: довжина 90 см, ширина 60 см', 'Chassis width: 600 mm'], AttributeFinding::CONFIRMED],
            'the wheelbase is another width' => [$chassis, 'cm', '50', ['Ширина шасі: 50 см', 'ширина колесной базы: 50 см'], AttributeFinding::SINGLE],
            'the whole product is another width' => [$chassis, 'cm', '62', ['Ширина шасі: 62 см', 'Розміри (ДхШхВ): 94х62х67 см'], AttributeFinding::SINGLE],
            'another width still contradicts' => [$chassis, 'cm', '60', ['Ширина шасі: 60 см', 'Ширина шасси: 60 см', 'ширина колесной базы: 61 см=61'], AttributeFinding::CONFLICT],
            'the product itself needs no name' => [['Коляски - Вага коляски, кг', 'Strollers - Stroller weight, kg'], 'kg', '9', ['Вага: 9 кг', 'Weight 9 kg'], AttributeFinding::CONFIRMED],
            'an end of a range is told by the end' => [['Коляски - Максимальна вага дитини, кг'], 'kg', '22', ['до 22 кг', 'максимум 22 кг'], AttributeFinding::CONFIRMED],
            'net of the whole' => [['Вага нетто, кг'], 'kg', '3', ['Вага: 3 кг', 'Вага 3 кг'], AttributeFinding::CONFIRMED],
            'short words name a part too' => [['uk' => 'Вага шасі, кг', 'ru' => 'Вес шасси, кг', 'en' => 'Weight, kg'], 'kg', '5', ['Вага: 5 кг', 'Вес: 5 кг'], AttributeFinding::SINGLE],
            'and are recognised' => [['Leg length, cm', 'Довжина для ніг, см'], 'cm', '70', ['Leg length: 70 cm', 'Leg length 70 cm'], AttributeFinding::CONFIRMED],
            'the name belongs to the first number only' => [$chassis, 'cm', '50', ['Chassis width: 60 cm; wheelbase width: 50 cm', 'Ширина шасі: 60 см, ширина колісної бази: 50 см'], AttributeFinding::SINGLE],
            'a heading does not cover another part' => [$chassis, 'cm', '50', ['Chassis: length 90 cm, wheelbase width 50 cm', 'Шасі: довжина 90 см, ширина бази 50 см'], AttributeFinding::SINGLE],
            'the same number once more' => [$chassis, 'cm', '60', ['Chassis width: 600 mm (60 cm)', 'Ширина шасі 60 см'], AttributeFinding::CONFIRMED],
            'the seat on the chassis is another thing' => [$chassis, 'cm', '50', ['Ширина сидіння на шасі: 50 см', 'Seat width on the chassis: 50 cm'], AttributeFinding::SINGLE],
            'what follows the name makes it exact' => [$chassis, 'cm', '62', ['Ширина шасі по задніх колесах: 62 см', 'Ширина (шасі): 62 см'], AttributeFinding::CONFIRMED],
            'another trade' => [['Довжина кабелю, м'], 'm', '5', ['Довжина: 5 м', 'Довжина кабелю 5 м'], AttributeFinding::SINGLE],
            'a power is one of the whole' => [['Потужність всмоктування, Вт'], 'w', '300', ['Потужність: 300 Вт', 'Потужність 300 Вт'], AttributeFinding::CONFIRMED],
        ];
    }

    #[Test]
    public function the_order_of_pages_does_not_choose_a_value(): void
    {
        $field = new AttributeField('a', 'Вага, кг', 'decimal', unit: 'kg', tolerance: 2.0);
        $seen = [self::seen('a', '5.9', 'https://one.example/x'), self::seen('a', '6', 'https://two.example/x')];
        $take = static fn (array $seen): ?string => (new AttributeConsensus(new ValueMatcher))->decide([$field], $seen, self::pages($seen))['a']->value;

        $this->assertNotNull($take($seen));
        $this->assertSame($take($seen), $take(array_reverse($seen)));
    }

    #[Test]
    public function how_often_sites_name_a_feature_is_learned_from_products_that_have_it(): void
    {
        $said = static fn (string $product, string $field, string $value, string ...$sites): array => ['product' => $product, 'field' => $field, 'value' => $value, 'sites' => $sites];

        $shares = FeatureMemory::learn([
            $said('p1', 'light', 'Yes', 'a', 'b', 'c'), $said('p1', 'size', '7', 'a', 'b', 'c', 'd'),
            // It has no light: that nobody mentions one says nothing.
            $said('p2', 'light', 'No', 'a'), $said('p2', 'size', '8', 'b', 'c'),
        ]);

        $this->assertSame(['light' => 0.5], $shares);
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
            [AttributeConsensus::PRIMARY_OR_TWO => AttributeFinding::CONFIRMED, AttributeConsensus::TWO => AttributeFinding::SINGLE, AttributeConsensus::THREE => AttributeFinding::SINGLE, AttributeConsensus::BEST_SUPPORTED => AttributeFinding::CONFIRMED, AttributeConsensus::CLEAR_SITES => AttributeFinding::CONFIRMED],
            array_map(static fn (array $verdict): string => $verdict['status'], $finding->policies),
        );

        // One shop against the manufacturer changes nothing in a list; for numbers see ADR-124.
        $list = [new AttributeField('a', 'A', 'select', options: ['7' => '7', '8' => '8'])];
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
        yield 'thousands' => ['Потужність, Вт', '1250', 'Потужність 1 250 Вт', true];
        yield 'the end of thousands' => ['Потужність, Вт', '250', 'Потужність 1 250 Вт', false];
        yield 'the start of thousands' => ['Потужність, Вт', '1', "Потужність 1\u{00A0}250 Вт", false];
        yield 'thousands with an apostrophe' => ['Power, W', '250', "Power 1'250 W", false];
        yield 'thousands of a charge' => ['Ємність акумулятора, мАг', '5', '5 000 мАг', false];
        yield 'thousands in words' => ['Ємність акумулятора, мАг', '20000', '20 тис. мАг', true];
        yield 'thousands in words, only the number' => ['Ємність акумулятора, мАг', '20', '20 тис. мАг', false];
        yield 'three sizes are no thousands' => ['Ширина, см', '60', '60 100 50 см', false];
        yield 'below zero' => ['Мінімальна температура, °C', '-20', 'Температура −20 °C', true];
        yield 'below zero, the sign is lost' => ['Мінімальна температура, °C', '20', 'Температура -20 °C', false];
        yield 'below zero in words' => ['Мінімальна температура, °C', '-20', 'до мінус 20 °C', true];
        yield 'a range from below zero' => ['Мінімальна температура, °C', '-20', 'від -20...+50 °C', true];
        yield 'the other end of it' => ['Максимальна температура, °C', '50', '-20...+50 °C', true];
        yield 'the other end is not below zero' => ['Максимальна температура, °C', '-50', '-20 – 50 °C', false];
        yield 'a dash of a range is no minus' => ['Максимальна температура, °C', '25', '5-25 °C', true];
        yield 'a dash or a minus' => ['Температура, °C', '20', 'Температура - 20 °C', false];
        yield 'a dash before a weight' => ['Вага, кг', '7', 'Вага -7 кг', true];
        yield 'a deviation' => ['Температура, °C', '5', '20 ± 5 °C', false];
        yield 'zero that is written' => ['Вік, міс.', '0', 'від 0 до 36 міс.', true];
        yield 'zero from birth' => ['Вік, міс.', '0', 'від народження', true];
        yield 'zero of another number' => ['Вага, кг', '0', 'Вага товару 15 кг', false];
        yield 'zero of nothing' => ['Вага, кг', '0', 'Вага товару невідома', false];
        yield 'a weight from birth' => ['Вага, кг', '0', 'від народження', false];
        yield 'a decimal comma or thousands' => ['Power, W', '1.25', 'Power 1,250 W', false];
        yield 'the page writes decimals with a point' => ['Power, W', '1250', 'Weight 7.5 kg, power 1,250 W', true];
        yield 'the page writes decimals with a comma' => ['Gewicht, kg', '1.25', 'Breite 7,5 cm, Gewicht 1,250 kg', true];
        yield 'two units of one value' => ['Вага, кг', '5.2', 'вага 5 кг 200 г', true];
        yield 'a part of two units' => ['Вага, кг', '5', 'вага 5 кг 200 г', false];
        yield 'a year and a half' => ['Вік, міс.', '18', 'від 1 року і 6 місяців', true];
        yield 'a part of a year and a half' => ['Вік, міс.', '6', 'від 1 року і 6 місяців', false];
        yield 'a fraction of an inch' => ['Діагональ, дюйм', '0.5', 'труба 1/2 дюйма', true];
        yield 'a part of a fraction' => ['Діагональ, дюйм', '2', 'труба 1/2 дюйма', false];
        yield 'a whole and a fraction' => ['Діагональ, дюйм', '1.5', '1 1/2 inch', true];
        yield 'pieces are no power' => ['Потужність, Вт', '2', '2 x 500 Вт', false];
        yield 'a number of toys is no weight' => ['Вага, кг', '7', '7 іграшок у комплекті', false];
        yield 'money is no weight' => ['Вага, кг', '7', 'Ціна $7', false];
        yield 'a model is no weight' => ['Вага, кг', '185', 'Коляска M185', false];
        yield 'a square metre is no two' => ['Площа, м²', '2', 'площа 5 м2', false];
        yield 'an hour of the day' => ['Вага, кг', '30', 'о 10:30', false];
        yield 'another measure with a stroke' => ['Вага, кг', '0.5', '0,5 кг/м', false];
        yield 'two units with a stroke' => ['Вага, кг', '15', '15 кг/33 lb', true];
        yield 'a unit in brackets' => ['Вага, кг', '7', 'Вага 7 (кг)', true];
        yield 'less than one without zero' => ['Weight, kg', '0.5', 'Weight .5 kg', true];
        yield 'less than one read as five' => ['Weight, kg', '5', 'Weight .5 kg', false];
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

        $this->assertSame($isProof, (new EvidenceReader)->objection($field, $number, $quote, $quote) === null);
    }

    /** @return iterable<string, array{string, string, string, string, ?string}> type, value, quote, page, objection */
    public static function changedQuotes(): iterable
    {
        $long = 'Вага виробу без упаковки з усіма аксесуарами та чохлом становить %s';
        yield 'a changed number in a long quote' => ['decimal', '7', sprintf($long, '7 кг'), sprintf($long, '8 кг'), 'quote_not_on_page'];
        yield 'a dropped word in a long quote' => ['decimal', '7', 'Вага виробу з усіма аксесуарами та чохлом становить 7 кг', sprintf('Вага виробу разом з усіма аксесуарами та чохлом становить %s', '7 кг'), null];
        yield 'words of two places' => ['decimal', '7', 'Вага коляски для прогулянок містом 7 кг', "Вага коляски для прогулянок містом: 9 кг\nСумка 7 кг", 'quote_not_on_page'];
        yield 'the start of thousands is cut off' => ['decimal', '250', 'Навантаження 250 кг', 'Навантаження 1 250 кг', 'quote_not_on_page'];
        yield 'only the end of a number' => ['decimal', '250', '250 кг', 'Навантаження 1 250 кг', 'value_not_in_quote'];
        yield 'the unit is cut off' => ['decimal', '7', 'Ширина 7', 'Ширина 7 см', 'value_not_in_quote'];
        yield 'the unit stands before' => ['decimal', '7', '7000', 'Weight (g): 7000', null];
        yield 'a decimal point is lost' => ['decimal', '75', 'Вага 75 кг', 'Вага 7.5 кг', 'quote_not_on_page'];
        yield 'a changed decimal sign' => ['decimal', '7', 'Вага 7', 'Вага 7,5 кг', 'value_not_in_quote'];
        yield 'an option' => ['select', '1', 'Захист від бічних ударів', 'Захист від бічних ударів', null];
        yield 'a denial after the quote' => ['select', '1', 'Захист від бічних ударів', 'Захист від бічних ударів: Ні', 'denied_on_page'];
        yield 'a denial before the quote' => ['select', '1', 'бічного захисту', 'крісло без бічного захисту', 'denied_on_page'];
        yield 'a denial inside the quote is dropped' => ['select', '1', 'сидіння цієї коляски можна легко повернути обличчям', 'сидіння цієї коляски не можна легко повернути обличчям', 'denied_on_page'];
        yield 'the option says no itself' => ['select', '2', 'Захист від бічних ударів', 'Захист від бічних ударів: Ні', null];
        yield 'a denial of the next sentence' => ['select', '1', 'Захист від бічних ударів', "Захист від бічних ударів.\nНе прати", null];
        yield 'a text with numbers of the page' => ['text', '60 x 50 см', 'Розмір 60 x 50 см', 'Розмір 60 x 50 см', null];
        yield 'a text with another number' => ['text', '60 x 80 см', 'Розмір 60 x 50 см', 'Розмір 60 x 50 см', 'value_not_in_quote'];
        yield 'yes or no' => ['boolean', '1', 'rain cover', 'rain cover not included', 'denied_on_page'];
    }

    #[Test]
    #[DataProvider('changedQuotes')]
    public function a_value_is_read_from_the_page_and_not_from_the_quote(string $type, string $value, string $quote, string $page, ?string $objection): void
    {
        $field = new AttributeField('x', 'Вага, кг', $type, options: $type === 'select' ? ['1' => 'Так', '2' => 'Ні'] : [], unit: $type === 'decimal' ? 'kg' : null);

        $this->assertSame($objection, (new EvidenceReader)->objection($field, $value, $quote, $page));
    }

    /** @return iterable<string, array{string, string, string, string, bool}> name of the field, value, quote, page, whether it proves it */
    public static function denials(): iterable
    {
        $sides = [
            'the whole line' => ['Дощовик: ні', 'Дощовик: ні'],
            'only the name' => ['Дощовик', 'Дощовик: ні'],
            'a cell of a table' => ['Дощовик', "Дощовик\nні\nКолір\nсірий"],
            'both cells of a table' => ["Дощовик\nні", "Дощовик\nні"],
            'no sign between' => ['Дощовик ні', 'Дощовик ні'],
            'a question' => ['Чи є дощовик? Ні', 'Чи є дощовик? Ні, але є чохол'],
            'a sign for no' => ['Дощовик', 'Дощовик: ✗'],
            'a dash for no' => ['Дощовик', 'Дощовик: —'],
            'not in the set' => ['Дощовик не входить у комплект', 'Дощовик не входить у комплект'],
            'in brackets' => ['Дощовик', 'Дощовик (не входить у комплект)'],
            'after a comma' => ['Дощовик', 'Дощовик, не входить у комплект'],
            'sold separately' => ['Дощовик', 'Дощовик продається окремо'],
            'a list that is not included' => ['Дощовик, сумка', 'Дощовик, сумка та підсклянник не входять у комплект'],
            'a list under a heading' => ['дощовик', "Не входить у комплект:\n- сумка\n- дощовик"],
            'without' => ['без дощовика', 'Коляска без дощовика'],
            'English' => ['Rain cover not included', 'Rain cover not included'],
            'English, short form' => ["Rain cover isn't included", "Rain cover isn't included"],
            'English, no' => ['no rain cover', 'There is no rain cover'],
            'German' => ['Regenschutz nicht enthalten', 'Regenschutz nicht enthalten'],
            'Polish' => ['Folia przeciwdeszczowa: brak', 'Folia przeciwdeszczowa: brak'],
        ];
        foreach ($sides as $name => [$quote, $page]) {
            yield $name.' is no yes' => ['Дощовик', 'Так', $quote, $page, false];
            yield $name.' is a no' => ['Дощовик', 'Ні', $quote, $page, true];
        }
        $sides = [
            'yes' => ['Дощовик: так', 'Дощовик: так'],
            'a sign for yes' => ['Дощовик', 'Дощовик: ✓'],
            'a cell with yes' => ['Дощовик', "Дощовик\nтак\nСумка\nні"],
            'in the set' => ['Дощовик у комплекті', 'Дощовик у комплекті.'],
            'not only' => ['не тільки сумка, а й дощовик', 'У комплекті не тільки сумка, а й дощовик'],
            'a denial of the next feature' => ['Дощовик: так; сумка: ні', 'Дощовик: так; сумка: ні'],
            'a denial of the next feature after a comma' => ['Дощовик: так, сумка: ні', 'Дощовик: так, сумка: ні'],
            'a denial of the next sentence' => ['Дощовик у комплекті', 'Дощовик у комплекті. Не прати'],
            'a list of another heading' => ['дощовик', "Не входить у комплект:\n- сумка\nУ комплекті:\n- дощовик"],
        ];
        foreach ($sides as $name => [$quote, $page]) {
            yield $name.' is a yes' => ['Дощовик', 'Так', $quote, $page, true];
            yield $name.' is no no' => ['Дощовик', 'Ні', $quote, $page, false];
        }
        yield 'the name in a menu and a denial in the table' => ['Дощовик', 'Так', 'Дощовик', "Дощовик\nКоляски\nДощовик: ні", false];
        yield 'a table with strokes' => ['Дощовик', 'Так', 'Дощовик|ні', '|Сумка|так|Дощовик|ні|', false];
        yield 'one thing of the set is missing' => ['Дощовик', 'Так', 'дощовик', 'Люлька, дощовик, без москітної сітки', true];
        yield 'a part of it is sold separately' => ['Встановлення автокрісла', 'Так', 'автокріслом', 'Сумісна з автокріслом (адаптери купуються окремо)', true];
        yield 'out of stock is no denial' => ['Дощовик', 'Так', 'дощовик у комплекті', 'дощовик у комплекті немає в наявності', true];
        yield 'a denial that comes later in the sentence' => ['Знімний чохол', 'Так', 'Чохол можна зняти', 'Чохол можна зняти, не розбираючи ремені', true];
        yield 'an answer about another characteristic before' => ['Матеріал', 'Шкіра', 'Матеріал: шкіра', "Чохол: ні\nМатеріал: шкіра", true];
        yield 'the same on one line' => ['Матеріал', 'Шкіра', 'Матеріал: шкіра', 'Чохол: ні Матеріал: шкіра Гарантія: немає', true];
        yield 'a contrast' => ['Бампер', 'Так', 'бампер служить ручкою', 'Стійка без опори, а бампер служить ручкою', true];
        yield 'zero as an answer' => ['Дощовик', 'Так', 'Дощовик', 'Дощовик: 0', false];
        yield 'a zero that is no answer' => ['Матеріал', 'Шкіра', 'шкіра', 'Крісло шкіра (0-36 кг)', true];
        yield 'a counter under the name' => ['Матеріал', 'Шкіра', 'Крісло шкіра', "Крісло шкіра\n0\nКошик", true];
        yield 'both answers to choose from' => ['Дощовик', 'Так', 'Дощовик: так / ні', 'Дощовик: так / ні', false];
        yield 'nobody knows, yes' => ['Дощовик', 'Так', 'Дощовик: не вказано', 'Дощовик: не вказано', false];
        yield 'nobody knows, no' => ['Дощовик', 'Ні', 'Дощовик: не вказано', 'Дощовик: не вказано', false];
        yield 'another thing is missing' => ['Дощовик', 'Ні', 'дощовик, без москітної сітки', 'Дощовик, без москітної сітки', false];
        yield 'a question with a denial' => ['Підходить для бігу', 'Так', 'Не підходить для бігу: так', 'Не підходить для бігу: так', false];
        yield 'a field that denies' => ['Без бісфенолу', 'Так', 'без бісфенолу', 'Пластик без бісфенолу', true];
        yield 'a field that denies, turned round' => ['Без бісфенолу', 'Ні', 'без бісфенолу', 'Пластик без бісфенолу', false];
        yield 'another trade' => ['Bluetooth', 'Так', 'Bluetooth: No', 'Bluetooth: No', false];

        yield 'a material' => ['Матеріал', 'Шкіра', 'шкіра', 'Матеріал: шкіра', true];
        yield 'a denied material' => ['Матеріал', 'Шкіра', 'Матеріал: не шкіра, а тканина', 'Матеріал: не шкіра, а тканина', false];
        yield 'the material instead of it' => ['Матеріал', 'Тканина', 'Матеріал: не шкіра, а тканина', 'Матеріал: не шкіра, а тканина', true];
        yield 'another material' => ['Матеріал', 'Шкіра', 'Матеріал: тканина', 'Матеріал: тканина', false];
        yield 'a material in another language' => ['Матеріал', 'Шкіра', 'Material: leather', 'Material: leather', true];
        yield 'a denied material in another language' => ['Матеріал', 'Шкіра', 'Material: not leather', 'Material: not leather', false];
        yield 'a value that denies' => ['Матеріал', 'Без покриття', 'без покриття', 'Рама без покриття', true];
        yield 'a value that denies, turned round' => ['Матеріал', 'Без покриття', 'покриття', 'Рама має покриття', false];

        yield 'from birth' => ['Вік від, міс.', '0', 'з самого народження', 'Коляска з самого народження', true];
        yield 'not from birth' => ['Вік від, міс.', '0', 'від народження', 'Не підходить від народження', false];
        yield 'not only from birth' => ['Вік від, міс.', '0', 'не лише від народження', 'Підходить не лише від народження', true];
        yield 'for newborns' => ['Вік від, міс.', '0', 'для новонароджених', 'Для новонароджених', true];
        yield 'not for newborns' => ['Вік від, міс.', '0', 'для новонароджених', 'Не рекомендується для новонароджених', false];
        yield 'months from birth' => ['Вік від, міс.', '0', '6 months from birth', '6 months from birth', false];
        yield 'a weight at birth' => ['Вік від, міс.', '0', 'вага при народженні', 'вага при народженні', false];
        yield 'from the first days' => ['Вік від, міс.', '0', 'з перших днів життя', 'Для дітей з перших днів життя', true];
        yield 'an ending after a number' => ['Вік від, міс.', '6', 'від 6-ти місяців', 'Вік дитини: від 6-ти місяців', true];
        yield 'an ending in a range' => ['Вага, кг', '9', 'От 9-ти до 36-ти кг', 'Вес ребенка : От 9-ти до 36-ти кг', true];
        yield 'must not exceed' => ['Вага, кг', '13', 'не повинна перевищувати 13 кг', 'Вага не повинна перевищувати 13 кг', true];
        yield 'birth starts a range' => ['Вік від, міс.', '0', 'birth to 4 years', 'Suitable: birth to 4 years', true];
        yield 'a limit in a denial' => ['Вага, кг', '22', 'понад 22 кг', 'Не призначено для дітей вагою понад 22 кг', true];
        yield 'a denied number' => ['Вага, кг', '9', 'Не підходить для дітей до 9 кг', 'Не підходить для дітей до 9 кг', false];
        yield 'a corrected number' => ['Вага, кг', '7', 'Вага не 7 кг, а 8 кг', 'Вага не 7 кг, а 8 кг', false];
        yield 'the right number after it' => ['Вага, кг', '8', 'Вага не 7 кг, а 8 кг', 'Вага не 7 кг, а 8 кг', true];
        yield 'a limit is no denial' => ['Вага, кг', '9', 'не більше 9 кг', 'Навантаження не більше 9 кг', true];
        yield 'a weight without a part' => ['Вага, кг', '7', 'Вага без люльки 7 кг', 'Вага без люльки 7 кг', true];
        yield 'a denial after the number' => ['Вага, кг', '9', 'вага до 9 кг', 'вага до 9 кг не підтримується', false];
    }

    #[Test]
    #[DataProvider('denials')]
    public function what_a_page_denies_is_never_proven_and_the_other_way_round(string $label, string $value, string $quote, string $page, bool $isProof): void
    {
        $fields = is_numeric($value)
            ? [new AttributeField('x', $label, 'decimal', unit: MeasureUnits::fromLabels(['uk' => $label]))]
            : (in_array($value, ['Так', 'Ні'], true)
                ? [new AttributeField('x', $label, 'boolean'), new AttributeField('x', $label, 'select', options: ['1' => 'Так', '2' => 'Ні'])]
                : [new AttributeField('x', $label, 'select', options: ['1' => 'Шкіра', '2' => 'Тканина', '3' => 'Без покриття'])]);

        foreach ($fields as $field) {
            $kept = (string) (new ValueMatcher)->match($field, $value);
            $this->assertSame($isProof, (new EvidenceReader)->objection($field, $kept, $quote, $page) === null, $field->type);
        }
    }

    #[Test]
    public function yes_and_no_are_the_same_in_every_language(): void
    {
        $field = new AttributeField('x', 'X', 'boolean');

        $this->assertSame(['1', '1', '0', null], array_map(static fn (string $value): ?string => (new ValueMatcher)->match($field, $value), ['Так', 'yes', 'Nein', 'maybe']));
        $this->assertSame('-20', (new ValueMatcher)->match(new AttributeField('x', 'X', 'decimal'), '−20'));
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

    #[Test]
    #[DataProvider('namesOfNothing')]
    public function a_value_that_means_nothing_is_stated_only_by_a_denial(string $name): void
    {
        $field = new AttributeField('x', 'Регулювання ручки', 'select', options: ['1' => 'Телескопічне', '2' => $name]);
        $objection = static fn (string $line): ?string => (new EvidenceReader)->objection($field, '2', $line, "Опис\n{$line}\nКолір: чорний");

        $this->assertNull($objection('Регулювання висоти ручки: Ні'));
        $this->assertNull($objection('Handle adjustment: No'));
        $this->assertNull($objection('Ручка без регулювання'));
        $this->assertNotNull($objection('Регулювання ручки: телескопічне'));
        $this->assertNotNull($objection('Регулювання ручки: так'));
    }

    /** @return iterable<array{string}> */
    public static function namesOfNothing(): iterable
    {
        yield from array_map(static fn (string $name): array => [$name], [
            'None', 'Немає', 'Отсутствует', 'Відсутнє', 'Без регулювання', 'Немає регулювання', 'Не регулюється', 'No adjustment', 'Not adjustable', 'Keine', 'Brak regulacji',
        ]);
    }
}
