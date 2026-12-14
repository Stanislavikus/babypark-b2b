<?php

namespace Tests\Unit\Lang;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FilamentTablesResultCountPluralizationTest extends TestCase
{
    private const KEY = 'filament-tables::table.result_count';

    #[Test]
    #[DataProvider('ukCountsProvider')]
    public function uk_result_count_pluralization(int $count, string $expected): void
    {
        app()->setLocale('uk');

        $translated = trans_choice(self::KEY, $count, ['count' => $count]);

        $this->assertSame($expected, $translated);
    }

    #[Test]
    #[DataProvider('ruCountsProvider')]
    public function ru_result_count_pluralization(int $count, string $expected): void
    {
        app()->setLocale('ru');

        $translated = trans_choice(self::KEY, $count, ['count' => $count]);

        $this->assertSame($expected, $translated);
    }

    #[Test]
    #[DataProvider('enCountsProvider')]
    public function en_result_count_pluralization(int $count, string $expected): void
    {
        app()->setLocale('en');

        $translated = trans_choice(self::KEY, $count, ['count' => $count]);

        $this->assertSame($expected, $translated);
    }

    /** @return array<string, array{int, string}> */
    public static function ukCountsProvider(): array
    {
        return [
            'zero' => [0, '0 результатів'],
            'one' => [1, '1 результат'],
            'two' => [2, '2 результати'],
            'four' => [4, '4 результати'],
            'five' => [5, '5 результатів'],
            'eleven' => [11, '11 результатів'],
            'twelve' => [12, '12 результатів'],
            'twenty_one' => [21, '21 результат'],
            'twenty_two' => [22, '22 результати'],
            'twenty_five' => [25, '25 результатів'],
            'one_hundred_one' => [101, '101 результат'],
            'one_hundred_eleven' => [111, '111 результатів'],
        ];
    }

    /** @return array<string, array{int, string}> */
    public static function ruCountsProvider(): array
    {
        return [
            'zero' => [0, '0 результатов'],
            'one' => [1, '1 результат'],
            'two' => [2, '2 результата'],
            'five' => [5, '5 результатов'],
            'eleven' => [11, '11 результатов'],
            'twelve' => [12, '12 результатов'],
            'twenty_one' => [21, '21 результат'],
            'twenty_two' => [22, '22 результата'],
            'twenty_five' => [25, '25 результатов'],
            'one_hundred_one' => [101, '101 результат'],
            'one_hundred_eleven' => [111, '111 результатов'],
        ];
    }

    /** @return array<string, array{int, string}> */
    public static function enCountsProvider(): array
    {
        return [
            'zero' => [0, 'No results'],
            'one' => [1, '1 result'],
            'two' => [2, '2 results'],
        ];
    }
}
