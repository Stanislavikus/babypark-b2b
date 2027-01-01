<?php

namespace Tests\Unit\ProductImport;

use App\Services\ProductImport\PackedColumns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PackedColumnsTest extends TestCase
{
    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     * @param  list<string>  $newHeaders
     * @param  list<list<string>>  $newValues
     */
    #[Test]
    #[DataProvider('files')]
    public function characteristics_of_one_cell_become_columns(array $headers, array $rows, array $newHeaders, array $newValues): void
    {
        $packed = new PackedColumns;
        $steps = $packed->find($headers, $rows);

        $this->assertSame([...$headers, ...$newHeaders], $packed->headers($headers, $steps));
        foreach ($rows as $i => $row) {
            $this->assertSame([...$row, ...$newValues[$i]], $packed->values($row, $steps, count($headers)));
        }
    }

    /** @return array<string, array{list<string>, list<list<string>>, list<string>, list<list<string>>}> */
    public static function files(): array
    {
        return [
            'pairs in a cell' => [['SKU', 'Характеристики'], [['1', 'Вага: 5 кг; Ширина, см: 60'], ['2', 'Вага: 7,2 кг; Колір: синій']], ['Вага', 'Ширина, см', 'Колір'], [['5 кг', '60', ''], ['7,2 кг', '', 'синій']]],
            'lines of a list' => [['SKU', 'Details'], [['1', '<ul><li>Weight: 5 kg</li><li>Power: 300 W</li></ul>']], ['Weight', 'Power'], [['5 kg', '300 W']]],
            'a name that is a column already' => [['SKU', 'Color', 'Data'], [['1', 'Red', 'color=Blue,size=M']], ['Data › color', 'size'], [['Blue', 'M']]],
            'repeated columns of names and values' => [
                ['Код', 'Назва_Характеристики', 'Одиниця_виміру_Характеристики', 'Значення_Характеристики', 'Назва_Характеристики', 'Одиниця_виміру_Характеристики', 'Значення_Характеристики'],
                [['1', 'Вага', 'кг', '5', 'Матеріал', '', 'сталь'], ['2', 'Матеріал', '', 'дерево', '', '', '']], ['Вага', 'Матеріал'], [['5 кг', 'сталь'], ['', 'дерево']],
            ],
            'free text, links and the name of the product' => [['Назва', 'Значення', 'Опис', 'Фото'], [['Стіл: дубовий', '5', 'Увага: тільки для дому. Міцний', 'https://a.example/1.jpg']], [], [[]]],
        ];
    }
}
