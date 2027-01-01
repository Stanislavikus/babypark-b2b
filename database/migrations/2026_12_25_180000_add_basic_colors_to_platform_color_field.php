<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The platform colour had two values. The basic colours of the names dictionary are added, nothing is changed or removed. */
return new class extends Migration
{
    private const OPTIONS = [
        ['code' => 'black', 'labels' => ['uk' => 'Чорний', 'ru' => 'Чёрный', 'en' => 'Black']],
        ['code' => 'white', 'labels' => ['uk' => 'Білий', 'ru' => 'Белый', 'en' => 'White']],
        ['code' => 'grey', 'labels' => ['uk' => 'Сірий', 'ru' => 'Серый', 'en' => 'Grey']],
        ['code' => 'beige', 'labels' => ['uk' => 'Бежевий', 'ru' => 'Бежевый', 'en' => 'Beige']],
        ['code' => 'brown', 'labels' => ['uk' => 'Коричневий', 'ru' => 'Коричневый', 'en' => 'Brown']],
        ['code' => 'light_blue', 'labels' => ['uk' => 'Блакитний', 'ru' => 'Голубой', 'en' => 'Light blue']],
        ['code' => 'green', 'labels' => ['uk' => 'Зелений', 'ru' => 'Зелёный', 'en' => 'Green']],
        ['code' => 'mint', 'labels' => ['uk' => 'М’ятний', 'ru' => 'Мятный', 'en' => 'Mint']],
        ['code' => 'red', 'labels' => ['uk' => 'Червоний', 'ru' => 'Красный', 'en' => 'Red']],
        ['code' => 'purple', 'labels' => ['uk' => 'Фіолетовий', 'ru' => 'Фиолетовый', 'en' => 'Purple']],
        ['code' => 'yellow', 'labels' => ['uk' => 'Жовтий', 'ru' => 'Жёлтый', 'en' => 'Yellow']],
        ['code' => 'orange', 'labels' => ['uk' => 'Помаранчевий', 'ru' => 'Оранжевый', 'en' => 'Orange']],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $field = DB::table('field_definitions')->whereNull('workspace_id')->where('code', 'color')->lockForUpdate()->first(['id', 'validation_rules']);

            if ($field === null) {
                return;
            }

            $rules = (array) json_decode((string) $field->validation_rules, true);
            $known = array_column($rules['options'] ?? [], 'code');
            $rules['options'] = [
                ...($rules['options'] ?? []),
                ...array_values(array_filter(self::OPTIONS, static fn (array $option): bool => ! in_array($option['code'], $known, true))),
            ];
            DB::table('field_definitions')->where('id', $field->id)->update([
                'validation_rules' => json_encode($rules, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
            ]);
        });
    }

    /** Products may use the added colours already, so they stay. */
    public function down(): void {}
};
