<?php

namespace Database\Factories;

use App\Models\DataSource;
use App\Models\SourceCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SourceCategory>
 */
class SourceCategoryFactory extends Factory
{
    protected $model = SourceCategory::class;

    public function definition(): array
    {
        return [
            'workspace_id' => fn (array $attributes) => DataSource::withoutWorkspaceScope()
                ->findOrFail($attributes['data_source_id'])
                ->workspace_id,
            'data_source_id' => DataSource::factory(),
            'external_id' => 'ext-'.Str::lower(Str::random(10)),
            'parent_external_id' => null,
            'name' => fake()->words(2, true),
            'localized_names' => null,
            'sort_order' => 0,
            'missing_since' => null,
        ];
    }

    public function missing(): static
    {
        return $this->state(fn (): array => [
            'missing_since' => now(),
        ]);
    }
}
