<?php

namespace Tests\Unit\ProductImport;

use App\Services\ProductImport\PackedColumns;
use App\Services\ProductImport\ProductImportFieldCoercion;
use App\Support\Fields\MeasureUnits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** ADR-130: a value is taken from a cell only when it can mean one thing. */
final class FileCellTest extends TestCase
{
    #[Test]
    // A unit beside the number, in the heading, or chosen by a person.
    #[TestWith(['1800 г', null, 'none', '1.8', null])]
    #[TestWith(['1 800 g', null, 'none', '1.8', null])]
    #[TestWith(['1800', 'g', 'none', '1.8', null])]
    #[TestWith(['1800', null, 'g', '1.8', null])]
    #[TestWith(['1800', null, 'g_to_kg', '1.8', null])]
    #[TestWith(['1800', 'kg', 'g', '1.8', null])]
    #[TestWith(['1.8 кг', 'g', 'none', '1.8', null])]
    #[TestWith(['1800', null, 'none', null, 'no_unit'])]
    // Something else is measured.
    #[TestWith(['45 cm', null, 'none', null, 'unit'])]
    #[TestWith(['1.8 kg', false, 'none', null, 'unit'])]
    // More than a number and a unit.
    #[TestWith(['25 kg incl. packaging', null, 'none', null, 'words'])]
    #[TestWith(['9-18 кг', null, 'none', null, 'words'])]
    #[TestWith(['5 кг 200 г', null, 'none', null, 'words'])]
    #[TestWith(['60x40 см', null, 'none', null, 'words'])]
    #[TestWith(['до 18 кг', null, 'none', null, 'number'])]
    #[TestWith(['1,250 кг', null, 'none', null, 'separator'])]
    #[TestWith(['1,250.5 г', null, 'none', '1.2505', null])]
    // Nothing is known.
    #[TestWith(['—', null, 'none', null, null])]
    #[TestWith(['N/A', null, 'none', null, null])]
    #[TestWith(['', null, 'none', null, null])]
    // The same product twice in one row.
    #[TestWith(['1800 г'.PackedColumns::CONFLICT.'1.8 кг', null, 'none', '1.8', null])]
    #[TestWith(['1800 г'.PackedColumns::CONFLICT.'2.3 кг', null, 'none', null, 'conflict'])]
    public function a_weight_in_kilograms(string $cell, string|false|null $heading, string $unit, ?string $value, ?string $reason): void
    {
        $read = ProductImportFieldCoercion::read($cell, ['code' => 'mass', 'data_type' => 'decimal', 'measure' => 'kg', 'heading' => $heading, 'unit' => $unit], '.');

        $this->assertSame(['value' => $value, 'reason' => $reason], $read);
    }

    #[Test]
    public function other_kinds_of_fields(): void
    {
        $read = static fn (string $cell, array $definition): array => array_values(ProductImportFieldCoercion::read($cell, ['code' => 'x', 'unit' => 'none', ...$definition], ','));

        $this->assertSame([2, null], $read('2000 г', ['data_type' => 'number', 'measure' => 'kg']));
        $this->assertSame([null, 'fraction'], $read('1800 г', ['data_type' => 'number', 'measure' => 'kg']));
        $this->assertSame(['1.5', null], $read('1,5', ['data_type' => 'decimal']));
        $this->assertSame([false, null], $read('-', ['data_type' => 'boolean']));
        // Nobody knows the unit of the field, so grams and kilograms must not meet in it.
        $this->assertSame([null, 'field_unit'], $read('1,5 кг', ['data_type' => 'decimal']));
        $this->assertSame([null, 'field_unit'], $read('1500', ['data_type' => 'decimal', 'heading' => false]));
        $this->assertSame([null, 'number'], $read('1,5 штуковини', ['data_type' => 'decimal']));
        $this->assertSame(['170', null], $read('170°', ['data_type' => 'decimal']));
        $this->assertSame([4, null], $read('4 шт', ['data_type' => 'number']));
        $this->assertSame([null, 'boolean'], $read('можливо', ['data_type' => 'boolean']));
        $this->assertSame([null, null], $read('-', ['data_type' => 'text']));
        $this->assertSame(['red', null], $read('Red'.PackedColumns::CONFLICT.'red', ['data_type' => 'select']));
        $this->assertSame([null, 'conflict'], $read('Red'.PackedColumns::CONFLICT.'Blue', ['data_type' => 'select']));
    }

    #[Test]
    #[TestWith(['Вага, г', 'kg', 'Вага', 'g'])]
    #[TestWith(['Weight (g)', 'kg', 'Weight', 'g'])]
    #[TestWith(['weight_g', 'kg', 'weight', 'g'])]
    #[TestWith(['Вага, г (нетто)', 'kg', 'Вага нетто', 'g'])]
    #[TestWith(['Висота (В), см', 'mm', 'Висота В', 'cm'])]
    #[TestWith(['Вага, см', 'kg', 'Вага', false])]
    #[TestWith(['Вага, кг, г', 'kg', 'Вага', false])]
    #[TestWith(['Вага', 'kg', 'Вага', null])]
    #[TestWith(['Потужність, Вт', 'w', 'Потужність', 'w'])]
    public function the_unit_of_a_heading(string $heading, string $unit, string $name, string|false|null $stated): void
    {
        $this->assertSame([$name, $stated], MeasureUnits::ofHeading($heading, $unit));
    }

    #[Test]
    #[TestWith(['Weight, g', true])]
    #[TestWith(['Вага (г)', true])]
    #[TestWith(['Вага г', true])]
    #[TestWith(['weight_g', true])]
    #[TestWith(['Довжина, м', true])]
    #[TestWith(['Weight', false])]
    #[TestWith(['Висота (В)', false])]
    #[TestWith(['Кількість, шт', false])]
    #[TestWith(['Кут нахилу, °', false])]
    #[TestWith(['Ціна за кг', false])]
    #[TestWith(['Ціна, грн', false])]
    public function a_heading_states_a_unit(string $heading, bool $isStated): void
    {
        $this->assertSame($isStated, MeasureUnits::isStated($heading, true));
    }
}
