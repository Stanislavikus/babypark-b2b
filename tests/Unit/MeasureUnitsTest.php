<?php

namespace Tests\Unit;

use App\Support\Fields\MeasureUnits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MeasureUnitsTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string|null}> */
    public static function labels(): array
    {
        return [
            ['uk', 'Вага, кг', 'kg'], ['en', 'Weight (kg)', 'kg'], ['de', 'Gewicht, Kilogramm', 'kg'], ['uk', 'Вага, kg', 'kg'],
            ['uk', 'Обʼєм кошика, л', 'l'], ['ru', 'Объём, л', 'l'], ['ru', 'Вес, г', 'g'],
            ['uk', 'Вік від (міс.)', 'month'], ['uk', 'Вік (років)', 'year'],
            // The same word is an hour in Ukrainian and a year in Russian.
            ['uk', 'Час роботи, год', 'h'], ['ru', 'Гарантия, год', 'year'],
            ['uk', 'Діагональ, дюйми', 'inch'], ['uk', 'Ємність, мА·год', 'mah'], ['uk', 'Щільність, г/м²', 'g_m2'], ['uk', 'Шум, дБ', 'db'],
            ['uk', 'Вага (макс)', null], ['en', 'Weight (min)', null], ['en', 'Weight (net)', null], ['uk', 'Розмір (M)', null], ['uk', 'Вага', null],
        ];
    }

    #[Test]
    #[DataProvider('labels')]
    public function a_label_names_its_unit(string $locale, string $label, ?string $unit): void
    {
        $this->assertSame($unit, MeasureUnits::fromLabels([$locale => $label]));
    }

    #[Test]
    public function labels_that_disagree_name_no_unit(): void
    {
        $this->assertSame('kg', MeasureUnits::fromLabels(['uk' => 'Вага, кг', 'ru' => null, 'en' => 'Weight']));
        $this->assertNull(MeasureUnits::fromLabels(['uk' => 'Вага, кг', 'en' => 'Weight, g']));
    }

    #[Test]
    public function values_are_converted_only_inside_one_measure(): void
    {
        $this->assertSame(7.0, MeasureUnits::convert(7000, 'g', 'kg'));
        $this->assertSame(68.58, MeasureUnits::convert(27, 'inch', 'cm'));
        $this->assertSame(100.0, MeasureUnits::convert(212, 'f', 'c'));
        $this->assertSame(24.0, MeasureUnits::convert(2, 'year', 'month'));
        $this->assertSame(5000.0, MeasureUnits::convert(5, 'ah', 'mah'));
        $this->assertNull(MeasureUnits::convert(1, 'kg', 'cm'));
        $this->assertNull(MeasureUnits::convert(1, 'month', 'day'), 'Months differ in length.');
        $this->assertNull(MeasureUnits::convert(1, 'kg', 'unknown'));
    }

    #[Test]
    public function every_unit_has_a_name_in_every_language_also_in_one_the_table_does_not_list(): void
    {
        foreach (['uk', 'ru', 'en', 'de', 'pl'] as $locale) {
            foreach (array_merge(...array_values(MeasureUnits::options($locale))) as $unit => $name) {
                $this->assertNotSame('', $name, $unit.' '.$locale);
                $this->assertDoesNotMatchRegularExpression('/\d/', $name);
            }
        }
        $this->assertSame('кг', MeasureUnits::symbol('kg', 'uk'));
        $this->assertSame('мА·год', MeasureUnits::symbol('mah', 'uk'));
        $this->assertSame('mAh', MeasureUnits::symbol('mah', 'pl'));
    }

    #[Test]
    public function the_dictionary_of_names_keeps_its_units_and_their_order(): void
    {
        $this->assertSame(
            ['mm', 'cm', 'm', 'inch', 'g', 'kg', 'ml', 'l', 'w', 'v', 'mah', 'mb', 'gb', 'tb', 'pcs', 'month', 'year'],
            array_column(MeasureUnits::forNames(), 0),
        );
        $this->assertSame(['g', 'г', 'г', 'g', 'g', 'гр'], MeasureUnits::forNames()[4]);
    }
}
