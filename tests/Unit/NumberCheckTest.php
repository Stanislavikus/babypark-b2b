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
        $this->assertSame(NumberCheck::WRONG_UNIT, $check->problem('Кількість швидкостей 5 Вт', 'uk'));
    }

    /**
     * @param  array<string, array{0: string, 1: array<string, string>, 2: ?string}>  $facts
     * @param  list<string>  $names
     */
    private function check(array $facts, array $names): NumberCheck
    {
        return new NumberCheck(
            array_map(static fn (array $fact): array => ['name' => $fact[1]['uk'], 'value' => $fact[0]], $facts),
            array_combine(array_keys($facts), array_map(static fn (string $code, array $fact): FieldDefinition => (new FieldDefinition)
                ->forceFill(['code' => $code, 'data_type' => 'decimal', 'localized_labels' => $fact[1], 'unit' => $fact[2]]), array_keys($facts), $facts)),
            $names,
        );
    }
}
