<?php

namespace Database\Factories;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DataSource>
 */
class DataSourceFactory extends Factory
{
    protected $model = DataSource::class;

    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::query()->where('is_default', true)->value('id'),
            'code' => 'test-'.Str::lower(Str::random(8)),
            'type' => DataSourceType::Odoo,
            'name' => fake()->words(2, true),
            'settings' => null,
            'sort_order' => 10,
            'is_active' => true,
        ];
    }

    public function forWorkspace(Workspace $workspace): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $workspace->id,
        ]);
    }

    public function odoo(): static
    {
        return $this->state(fn (): array => [
            'type' => DataSourceType::Odoo,
            'code' => 'odoo-'.Str::lower(Str::random(6)),
        ]);
    }

    public function onec(): static
    {
        return $this->state(fn (): array => [
            'type' => DataSourceType::Onec,
            'code' => 'onec-'.Str::lower(Str::random(6)),
        ]);
    }

    public function fileSource(): static
    {
        return $this->state(fn (): array => [
            'type' => DataSourceType::File,
            'code' => 'file-'.Str::lower(Str::random(6)),
        ]);
    }
}
