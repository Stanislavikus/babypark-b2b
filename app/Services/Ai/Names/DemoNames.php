<?php

namespace App\Services\Ai\Names;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;

/** Demonstration products with their own type words, so the rule can be seen before a workspace fills its dictionary. */
final class DemoNames
{
    /** @var array{types: list<array<string, mixed>>, products: list<array<string, mixed>>}|null */
    private ?array $data = null;

    /** @return array<string, NameProduct> */
    public function products(): array
    {
        return Arr::mapWithKeys($this->data()['products'], static fn (array $product): array => [
            $product['key'] => new NameProduct(...$product),
        ]);
    }

    /**
     * The words of the workspace come first.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function settings(array $settings): array
    {
        return [...$settings, 'types' => [...$settings['types'], ...$this->data()['types']]];
    }

    /** @return array{types: list<array<string, mixed>>, products: list<array<string, mixed>>} */
    private function data(): array
    {
        return $this->data ??= File::json(resource_path('ai/demo/names.json'));
    }
}
