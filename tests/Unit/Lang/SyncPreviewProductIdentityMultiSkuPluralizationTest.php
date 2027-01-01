<?php

namespace Tests\Unit\Lang;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncPreviewProductIdentityMultiSkuPluralizationTest extends TestCase
{
    #[Test]
    #[DataProvider('ukCountsProvider')]
    public function uk_multi_sku_pluralization(int $count, string $expectedFragment): void
    {
        app()->setLocale('uk');

        $translated = trans_choice('sync_preview.product_identity.multi_sku', $count, ['count' => $count]);

        $this->assertStringContainsString($expectedFragment, $translated);
        $this->assertStringStartsWith((string) $count, $translated);
    }

    #[Test]
    #[DataProvider('ruCountsProvider')]
    public function ru_multi_sku_pluralization(int $count, string $expectedFragment): void
    {
        app()->setLocale('ru');

        $translated = trans_choice('sync_preview.product_identity.multi_sku', $count, ['count' => $count]);

        $this->assertStringContainsString($expectedFragment, $translated);
        $this->assertStringStartsWith((string) $count, $translated);
    }

    /** @return array<string, array{int, string}> */
    public static function ukCountsProvider(): array
    {
        return [
            'one' => [1, 'артикул'],
            'two' => [2, 'артикули'],
            'five' => [5, 'артикулів'],
            'eleven' => [11, 'артикулів'],
            'twenty_one' => [21, 'артикул'],
            'twenty_two' => [22, 'артикули'],
        ];
    }

    /** @return array<string, array{int, string}> */
    public static function ruCountsProvider(): array
    {
        return [
            'one' => [1, 'артикул'],
            'two' => [2, 'артикула'],
            'five' => [5, 'артикулов'],
            'eleven' => [11, 'артикулов'],
            'twenty_one' => [21, 'артикул'],
            'twenty_two' => [22, 'артикула'],
        ];
    }
}
