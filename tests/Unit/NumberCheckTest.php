<?php

namespace Tests\Unit;

use App\Models\FieldDefinition;
use App\Services\Ai\Texts\NumberCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class NumberCheckTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: ?string}> */
    public static function pushchair(): array
    {
        return [
            ['uk', 'Вага коляски 7 кг', null],
            ['uk', 'Вага коляски 22 кг', NumberCheck::OTHER_FACT],
            ['uk', 'Вага коляски 7 г', NumberCheck::WRONG_UNIT],
            ['uk', 'Вага коляски 8 кг', NumberCheck::UNKNOWN],
            ['uk', 'Вага 22 кг', NumberCheck::OTHER_FACT],
            ['uk', 'Максимальна вага дитини: 7 кг', NumberCheck::OTHER_FACT],
            ['uk', 'Коляска вагою 7 кг розрахована на дитину вагою до 22 кг.', null],
            ['uk', 'Ширина 60 см, висота 104,5 см', null],
            ['uk', 'Висота 60 см', NumberCheck::OTHER_FACT],
            ['uk', 'Розміри 60 × 104,5 см', null],
            ['uk', 'Для дітей віком 6–36 місяців', null],
            ['uk', 'Коляска Nordo Air 3', null],
            ['ru', 'Вес коляски 22 кг', NumberCheck::OTHER_FACT],
            ['en', 'Weight 7 kg, for a child of up to 22 kg', null],
            // No name of the characteristic in this language: a person looks.
            ['de', 'Gewicht 22 kg', NumberCheck::OTHER_FACT],
        ];
    }

    #[Test]
    #[DataProvider('pushchair')]
    public function a_number_stands_with_its_own_characteristic(string $locale, string $text, ?string $problem): void
    {
        app()->setLocale('uk');
        $check = $this->check([
            'weight' => ['7', ['uk' => 'Вага коляски', 'ru' => 'Вес коляски', 'en' => 'Weight of the pushchair'], 'kg'],
            'child' => ['22', ['uk' => 'Максимальна вага дитини', 'ru' => 'Максимальный вес ребёнка', 'en' => 'Maximum weight of the child'], 'kg'],
            'height' => ['104.5', ['uk' => 'Висота, см', 'en' => 'Height, cm'], null],
            'width' => ['60', ['uk' => 'Ширина, см', 'en' => 'Width, cm'], null],
            'age' => ['6–36 міс', ['uk' => 'Вік'], null],
        ], ['Коляска Nordo Air 3', 'Nordo', 'Коляски']);

        $this->assertSame($problem, $check->problem($text, $locale));
    }

    /** @return list<array{0: list<string>, 1: string, 2: ?string}> filled characteristics, text, problem */
    public static function withoutTheOther(): array
    {
        $other = NumberCheck::OTHER_FACT;

        return [
            [['child'], 'Вага коляски 22 кг', $other],
            [['child'], 'Коляска важить 22 кг', $other],
            [['child'], 'Коляска вагою 22 кг', $other],
            [['child'], 'Максимальна вага дитини 22 кг', null],
            [['child'], 'Розрахована на дитину вагою до 22 кг', null],
            [['child'], 'Для дитини до 22 кг', null],
            [['child'], 'Мінімальна вага дитини 22 кг', $other],
            [['weight'], 'Максимальна вага дитини 7 кг', $other],
            [['weight'], 'Коляска розрахована на дитину вагою до 7 кг', $other],
            [['weight'], 'Вага коляски 7 кг', null],
            [['weight'], 'Вага: 7 кг', null],
            [['weight'], 'Коляска вагою 7 кг', null],
            [['weight'], 'Вага коляски -7 кг', NumberCheck::UNKNOWN],
            [['weight'], 'Вага коляски −7 кг', NumberCheck::UNKNOWN],
            [['weight'], 'Вага коляски мінус 7 кг', NumberCheck::UNKNOWN],
            [['weight'], 'Вага коляски – 7 кг', null],
            [['frost'], 'Стійкість до морозу до −20 °C', null],
            [['frost'], 'Стійкість до морозу до 20 °C', NumberCheck::UNKNOWN],
            [['folded'], 'Висота 65 см', $other],
            [['folded'], 'Висота у складеному вигляді 65 см', null],
            [['wheels'], 'Коляска має 4 колеса', null],
            [['wheels'], 'Кількість положень спинки 4', $other],
            [['wheels'], '4 положення спинки', $other],
            [['weight', 'child'], 'Коляска важить 7 кг і розрахована на дітей вагою до 22 кг', null],
            [['load'], 'Кошик витримує до 1500 г', null],
            [['load'], 'Максимальне навантаження на кошик 1500 г', null],
            [['load'], 'Вага кошика 1500 г', $other],
            [['kind'], 'Тип: 3 в 1', null],
            [['kind'], 'Коляска 3 в 1', null],
            [['load'], 'Навантаження кошика 1 500 г', null],
        ];
    }

    /** The shop may lack the other characteristic altogether, or this product may have it empty. */
    #[Test]
    #[DataProvider('withoutTheOther')]
    public function a_number_is_held_also_when_nothing_competes_with_it(array $filled, string $text, ?string $problem): void
    {
        app()->setLocale('uk');
        $facts = [
            'weight' => ['7', ['uk' => 'Вага коляски'], 'kg'],
            'child' => ['22', ['uk' => 'Максимальна вага дитини'], 'kg'],
            'frost' => ['-20', ['uk' => 'Стійкість до морозу'], 'c'],
            'folded' => ['65', ['uk' => 'Висота у складеному вигляді'], 'cm'],
            'height' => ['104', ['uk' => 'Висота'], 'cm'],
            'wheels' => ['4', ['uk' => 'Кількість коліс'], 'none'],
            'positions' => ['5', ['uk' => 'Кількість положень спинки'], 'none'],
            'load' => ['1500', ['uk' => 'Навантаження кошика'], 'g'],
        ];
        $kind = ['kind' => ['3 в 1', ['uk' => 'Тип'], null]];
        $names = ['Коляска Nordo Air', 'Nordo', 'Коляски'];

        $this->assertSame($problem, $this->check(array_intersect_key($facts + $kind, array_flip($filled)), $names)->problem($text, 'uk'), 'No such characteristic in the shop.');
        $this->assertSame($problem, $this->check(array_intersect_key($facts + $kind, array_flip($filled)), $names, array_diff_key($facts, array_flip($filled)))->problem($text, 'uk'), 'Empty for this product.');
    }

    #[Test]
    public function it_works_for_another_trade(): void
    {
        app()->setLocale('uk');
        $check = $this->check([
            'power' => ['800', ['uk' => 'Потужність'], 'w'],
            'peak' => ['1500', ['uk' => 'Пікова потужність'], 'w'],
            'mark' => ['5', ['uk' => 'Кількість швидкостей'], 'none'],
        ], ['Блендер Volta 5', 'Volta', 'Блендери']);

        $this->assertNull($check->problem('Потужність 800 Вт, пікова потужність 1500 Вт', 'uk'));
        $this->assertSame(NumberCheck::OTHER_FACT, $check->problem('Пікова потужність 800 Вт', 'uk'));
        $this->assertNull($check->problem('Має 5 швидкостей', 'uk'));
        $table = $this->check(['kind' => ['лофт', ['uk' => 'Стиль'], null]], ['Стіл Nordo 140', 'Nordo', 'Столи'], ['step' => ['', ['uk' => 'Крок замовлення'], 'none']]);
        $this->assertNull($table->problem('Стіл Nordo 140 у стилі лофт', 'uk'), 'A characteristic of words does not compete for the number of the model.');
        $only = $this->check(['peak' => ['1500', ['uk' => 'Пікова потужність'], 'w']], ['Блендер Volta', 'Volta', 'Блендери']);
        $this->assertSame(NumberCheck::OTHER_FACT, $only->problem('Потужність 1500 Вт', 'uk'));
        $this->assertSame(NumberCheck::WRONG_UNIT, $check->problem('Кількість швидкостей 5 Вт', 'uk'));
    }

    /**
     * @param  array<string, array{0: string, 1: array<string, string>, 2: ?string}>  $facts
     * @param  list<string>  $names
     * @param  array<string, array{0: string, 1: array<string, string>, 2: ?string}>  $empty  characteristics of the shop this product lacks
     */
    private function check(array $facts, array $names, array $empty = []): NumberCheck
    {
        $all = $facts + $empty;

        return new NumberCheck(
            array_map(static fn (array $fact): array => ['name' => $fact[1]['uk'], 'value' => $fact[0]], $facts),
            array_combine(array_keys($all), array_map(static fn (string $code, array $fact): FieldDefinition => (new FieldDefinition)
                ->forceFill(['code' => $code, 'data_type' => $code === 'kind' ? 'text' : 'decimal', 'localized_labels' => $fact[1], 'unit' => $fact[2]]), array_keys($all), $all)),
            $names,
        );
    }
}
