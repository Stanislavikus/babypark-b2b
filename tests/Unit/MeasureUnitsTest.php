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
            // Case tells units apart. What it leaves in doubt is left to a person.
            ['en', 'Frequency, MHz', 'mhz'], ['en', 'Frequency, mhz', 'mhz'], ['en', 'Frequency, mHz', null], ['uk', 'Вага, KG', 'kg'],
            ['en', 'Memory, MB', 'mb'], ['en', 'Memory, Mb', null], ['ru', 'Память, Гб', 'gb'], ['en', 'Speed, Mbit/s', 'mbit_s'],
            ['en', 'Current, mA', 'ma'], ['en', 'Current, MA', null], ['en', 'Torque, Nm', 'nm'], ['en', 'Torque, nm', null], ['en', 'Wavelength, nm', 'nanometer'],
            // «г» is a gram or a year, and only the label can tell.
            ['ru', 'Возраст, г.', 'year'], ['ru', 'Гарантия, г.', 'year'], ['ru', 'Вес, г.', 'g'], ['ru', 'Белки, г', 'g'], ['ru', 'Параметр, г.', null],
            ['uk', 'Гарантія, год', null], ['de', 'Garantie, J', 'year'], ['de', 'Energie, J', 'j'],
            ['uk', 'Вага кг', 'kg'], ['uk', 'Вага, кг (макс.)', 'kg'], ['uk', 'Час роботи, мин', 'min'], ['uk', 'Шум, дБ(А)', 'db'], ['uk', 'Ємність, мaч', 'mah'],
            ['uk', 'Колірна температура, К', 'k'], ['uk', 'Тиск, мм рт. ст.', 'mmhg'], ['uk', 'Компресія, DEN', 'den'], ['ru', 'Мощность, л.с.', 'ps'], ['en', 'Power, hp', 'hp'],
        ];
    }

    #[Test]
    #[DataProvider('labels')]
    public function a_label_names_its_unit(string $locale, string $label, ?string $unit): void
    {
        $this->assertSame($unit, MeasureUnits::fromLabels([$locale => $label]));
    }

    #[Test]
    public function spellings_of_suppliers_are_understood(): void
    {
        $wrong = [];
        foreach (require dirname(__DIR__).'/Fixtures/measure_spellings.php' as $units => $words) {
            foreach ($words as $word) {
                $found = array_filter(array_map(static fn (string $locale): ?string => MeasureUnits::fromLabels([$locale => 'Параметр, '.$word]), ['uk', 'ru', 'en']));
                $found = array_values(array_unique($found));
                sort($found);
                if (implode('|', $found) !== (string) $units) {
                    $wrong[] = "{$word}: ".implode('|', $found)." instead of {$units}";
                }
            }
        }
        $this->assertSame([], $wrong);
    }

    #[Test]
    public function every_unit_is_converted_there_and_back_inside_its_measure(): void
    {
        foreach (MeasureUnits::options('uk') as $units) {
            foreach (array_keys($units) as $from) {
                foreach (array_keys($units) as $to) {
                    $there = MeasureUnits::convert(7, $from, $to);
                    $this->assertNotNull($there, "{$from} {$to}");
                    $this->assertEqualsWithDelta(7.0, MeasureUnits::convert($there, $to, $from), 1e-6, "{$from} {$to}");
                }
            }
        }
    }

    #[Test]
    public function the_code_of_a_field_helps_when_its_label_names_nothing(): void
    {
        $this->assertSame('cm', MeasureUnits::fromLabels(['uk' => 'Ширина'], 'c_width_cm'));
        $this->assertSame('kg', MeasureUnits::fromLabels(['uk' => 'Вага, кг'], 'c_weight_mm'));
        $this->assertNull(MeasureUnits::fromLabels(['uk' => 'Ширина'], 'c_width'));
        $this->assertSame(['mm', 'cm', 'm', 'inch'], MeasureUnits::suggestions(['uk' => 'Ширина шасі']));
        $this->assertTrue(MeasureUnits::isCountless(['uk' => 'Кількість коліс']));
        $this->assertFalse(MeasureUnits::isCountless(['uk' => 'Ширина']));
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
        // Known values of units the table of ICU composes from parts.
        foreach ([[1, 'gal', 'l', 3.785411784], [1, 'psi', 'pa', 6894.75729317], [1, 'mmhg', 'pa', 133.322387415], [90, 'km_h', 'm_s', 25.0], [1, 'mph', 'km_h', 1.609344],
            [1, 'gib', 'mib', 1024.0], [1, 'kwh', 'j', 3600000.0], [1, 'cfm', 'm3_h', 1.69901079552], [1, 'ps', 'w', 735.49875], [1, 'oz_yd2', 'g_m2', 33.9057474749],
            [1, 'lbf_ft', 'nm', 1.35581794833], [10000, 'mm_h2o', 'bar', 0.980665], [1, 'are', 'm2', 100.0], [1, 't', 'kg', 1000.0], [1, 'kgf', 'n', 9.80665], [1, 'percent', 'ppm', 10000.0]] as [$value, $from, $to, $expected]) {
            $this->assertSame($expected, MeasureUnits::convert($value, $from, $to), "{$from} {$to}");
        }
        $this->assertSame(0.0, MeasureUnits::differencePercent(7, MeasureUnits::convert(7000, 'g', 'kg')));
        $this->assertSame(2.0, MeasureUnits::differencePercent(98, 100));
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
                $this->assertDoesNotMatchRegularExpression('/\d/', str_replace('H₂O', '', $name));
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
