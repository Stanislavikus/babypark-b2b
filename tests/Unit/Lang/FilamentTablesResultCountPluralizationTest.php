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
    public function uk_result_count_pluralization(int $count, string $expectedFragment): void
    {
        app()->setLocale('uk');

        $translated = trans_choice(self::KEY, $count, ['count' => $count]);

        $this->assertStringContainsString($expectedFragment, $translated);
        $this->assertStringStartsWith((string) $count, $translated);
    }

    #[Test]
    #[DataProvider('ruCountsProvider')]
    public function ru_result_count_pluralization(int $count, string $expectedFragment): void
    {
        app()->setLocale('ru');

        $translated = trans_choice(self::KEY, $count, ['count' => $count]);

        $this->assertStringContainsString($expectedFragment, $translated);
        $this->assertStringStartsWith((string) $count, $translated);
    }

    /** @return array<string, array{int, string}> */
    public static function ukCountsProvider(): array
    {
        return [
            'zero' => [0, 'результатів'],
            'one' => [1, 'результат'],
            'two' => [2, 'результати'],
            'five' => [5, 'результатів'],
            'eleven' => [11, 'результатів'],
            'twenty_one' => [21, 'результат'],
            'twenty_two' => [22, 'результати'],
            'one_hundred_one' => [101, 'результат'],
        ];
    }

    /** @return array<string, array{int, string}> */
    public static function ruCountsProvider(): array
    {
        return [
            'zero' => [0, 'результатов'],
            'one' => [1, 'результат'],
            'two' => [2, 'результата'],
            'five' => [5, 'результатов'],
            'eleven' => [11, 'результатов'],
            'twenty_one' => [21, 'результат'],
            'twenty_two' => [22, 'результата'],
            'one_hundred_one' => [101, 'результат'],
        ];
    }
}
