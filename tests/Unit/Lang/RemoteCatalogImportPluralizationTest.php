<?php

namespace Tests\Unit\Lang;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RemoteCatalogImportPluralizationTest extends TestCase
{
    /** @var list<int> */
    private const COUNTS = [0, 1, 2, 4, 5, 11, 12, 21, 22, 25, 101];

    #[Test]
    public function import_plural_keys_have_no_brace_placeholders(): void
    {
        foreach (['uk', 'ru', 'en'] as $locale) {
            $decoded = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
            foreach ($decoded as $key => $value) {
                if (! is_string($key) || ! str_starts_with($key, 'product_channels.remote_catalog.import.')) {
                    continue;
                }
                if (! is_string($value) || ! str_contains($value, '|')) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression(
                    '/\{[A-Za-z_]+\}/',
                    $value,
                    "{$locale}:{$key} must not use {brace} placeholders",
                );
            }
        }
    }

    #[Test]
    public function banner_line_trans_choice_matches_hand_written_uk_ru_en_forms(): void
    {
        $key = 'product_channels.remote_catalog.import.banner.line';

        $expectedUk = [
            0 => 'Ще немає в платформі: 0 товарів з Magento',
            1 => 'Ще немає в платформі: 1 товар з Magento',
            2 => 'Ще немає в платформі: 2 товари з Magento',
            4 => 'Ще немає в платформі: 4 товари з Magento',
            5 => 'Ще немає в платформі: 5 товарів з Magento',
            11 => 'Ще немає в платформі: 11 товарів з Magento',
            12 => 'Ще немає в платформі: 12 товарів з Magento',
            21 => 'Ще немає в платформі: 21 товар з Magento',
            22 => 'Ще немає в платформі: 22 товари з Magento',
            25 => 'Ще немає в платформі: 25 товарів з Magento',
            101 => 'Ще немає в платформі: 101 товар з Magento',
        ];

        $expectedRu = [
            0 => 'Ещё нет в платформе: 0 товаров из Magento',
            1 => 'Ещё нет в платформе: 1 товар из Magento',
            2 => 'Ещё нет в платформе: 2 товара из Magento',
            4 => 'Ещё нет в платформе: 4 товара из Magento',
            5 => 'Ещё нет в платформе: 5 товаров из Magento',
            11 => 'Ещё нет в платформе: 11 товаров из Magento',
            12 => 'Ещё нет в платформе: 12 товаров из Magento',
            21 => 'Ещё нет в платформе: 21 товар из Magento',
            22 => 'Ещё нет в платформе: 22 товара из Magento',
            25 => 'Ещё нет в платформе: 25 товаров из Magento',
            101 => 'Ещё нет в платформе: 101 товар из Magento',
        ];

        $expectedEn = [
            0 => 'Not in the platform yet: 0 products from Magento',
            1 => 'Not in the platform yet: 1 product from Magento',
            2 => 'Not in the platform yet: 2 products from Magento',
            4 => 'Not in the platform yet: 4 products from Magento',
            5 => 'Not in the platform yet: 5 products from Magento',
            11 => 'Not in the platform yet: 11 products from Magento',
            12 => 'Not in the platform yet: 12 products from Magento',
            21 => 'Not in the platform yet: 21 products from Magento',
            22 => 'Not in the platform yet: 22 products from Magento',
            25 => 'Not in the platform yet: 25 products from Magento',
            101 => 'Not in the platform yet: 101 products from Magento',
        ];

        foreach (self::COUNTS as $count) {
            $this->assertSame($expectedUk[$count], trans_choice($key, $count, ['count' => $count], 'uk'));
            $this->assertSame($expectedRu[$count], trans_choice($key, $count, ['count' => $count], 'ru'));
            $this->assertSame($expectedEn[$count], trans_choice($key, $count, ['count' => $count], 'en'));
        }
    }

    #[Test]
    public function dialog_selected_trans_choice_matches_hand_written_uk_forms(): void
    {
        $key = 'product_channels.remote_catalog.import.dialog.selected';

        $expectedUk = [
            1 => 'Вибрано 1 товар',
            2 => 'Вибрано 2 товари',
            5 => 'Вибрано 5 товарів',
            21 => 'Вибрано 21 товар',
        ];

        foreach ($expectedUk as $count => $expected) {
            $this->assertSame($expected, trans_choice($key, $count, ['count' => $count], 'uk'));
        }
    }

    #[Test]
    public function dialog_creatable_trans_choice_matches_hand_written_uk_and_ru(): void
    {
        $key = 'product_channels.remote_catalog.import.dialog.creatable';

        $expectedUk = [
            0 => 'Створимо 0 нових',
            1 => 'Створимо 1 новий',
            2 => 'Створимо 2 нові',
            4 => 'Створимо 4 нові',
            5 => 'Створимо 5 нових',
            11 => 'Створимо 11 нових',
            12 => 'Створимо 12 нових',
            21 => 'Створимо 21 новий',
            22 => 'Створимо 22 нові',
            25 => 'Створимо 25 нових',
            101 => 'Створимо 101 новий',
        ];

        $expectedRu = [
            0 => 'Создадим 0 новых',
            1 => 'Создадим 1 новый',
            2 => 'Создадим 2 новых',
            4 => 'Создадим 4 новых',
            5 => 'Создадим 5 новых',
            11 => 'Создадим 11 новых',
            12 => 'Создадим 12 новых',
            21 => 'Создадим 21 новый',
            22 => 'Создадим 22 новых',
            25 => 'Создадим 25 новых',
            101 => 'Создадим 101 новый',
        ];

        foreach (self::COUNTS as $count) {
            $this->assertSame($expectedUk[$count], trans_choice($key, $count, ['count' => $count], 'uk'));
            $this->assertSame($expectedRu[$count], trans_choice($key, $count, ['count' => $count], 'ru'));
        }
    }

    #[Test]
    public function other_import_pipe_keys_match_hand_written_strings_per_locale(): void
    {
        $staticUk = [
            'product_channels.remote_catalog.import.banner.import_all' => 'Імпортувати все (:count)',
            'product_channels.remote_catalog.import.dialog.skipped_exists' => ':count уже є в платформі з таким SKU (пропускаємо)',
            'product_channels.remote_catalog.import.dialog.submit' => 'Імпортувати :count',
            'product_channels.remote_catalog.import.preview.skipped_exists_list' => 'Не імпортуємо: :count — уже є в платформі з таким SKU',
        ];
        $staticRu = [
            'product_channels.remote_catalog.import.banner.import_all' => 'Импортировать все (:count)',
            'product_channels.remote_catalog.import.dialog.skipped_exists' => ':count уже есть в платформе с таким SKU (пропускаем)',
            'product_channels.remote_catalog.import.dialog.submit' => 'Импортировать :count',
            'product_channels.remote_catalog.import.preview.skipped_exists_list' => 'Не импортируем: :count — уже есть в платформе с таким SKU',
        ];
        $staticEn = [
            'product_channels.remote_catalog.import.banner.import_all' => 'Import all (:count)',
            'product_channels.remote_catalog.import.dialog.creatable' => 'Will create :count new',
            'product_channels.remote_catalog.import.dialog.skipped_exists' => ':count already in platform with this SKU (skipped)',
            'product_channels.remote_catalog.import.dialog.submit' => 'Import :count',
            'product_channels.remote_catalog.import.preview.skipped_exists_list' => 'Not importing: :count already in platform with this SKU',
        ];

        foreach (self::COUNTS as $count) {
            foreach ($staticUk as $key => $template) {
                $expected = str_replace(':count', (string) $count, $template);
                $this->assertSame($expected, trans_choice($key, $count, ['count' => $count], 'uk'));
            }
            foreach ($staticRu as $key => $template) {
                $expected = str_replace(':count', (string) $count, $template);
                $this->assertSame($expected, trans_choice($key, $count, ['count' => $count], 'ru'));
            }
            foreach ($staticEn as $key => $template) {
                $expected = str_replace(':count', (string) $count, $template);
                $this->assertSame($expected, trans_choice($key, $count, ['count' => $count], 'en'));
            }
        }

        $progressKey = 'product_channels.remote_catalog.import.progress.line';
        foreach (self::COUNTS as $processed) {
            $replace = ['processed' => $processed, 'total' => 100];
            $this->assertSame(
                "Імпортовано {$processed} з 100",
                trans_choice($progressKey, $processed, $replace, 'uk'),
            );
            $this->assertSame(
                "Импортировано {$processed} из 100",
                trans_choice($progressKey, $processed, $replace, 'ru'),
            );
            $this->assertSame(
                "Imported {$processed} of 100",
                trans_choice($progressKey, $processed, $replace, 'en'),
            );
        }
    }
}
