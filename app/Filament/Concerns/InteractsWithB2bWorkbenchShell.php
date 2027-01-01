<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\FieldDefinitionResource;
use App\Filament\Resources\ProductResource;

trait InteractsWithB2bWorkbenchShell
{
    public function b2bWorkbenchCanAccessCategories(): bool
    {
        return CategoryResource::canAccess();
    }

    public function b2bWorkbenchCanAccessAttributes(): bool
    {
        return FieldDefinitionResource::canAccess();
    }

    public function b2bWorkbenchCategoriesUrl(): string
    {
        return CategoryResource::getUrl('index');
    }

    public function b2bWorkbenchAttributesUrl(): string
    {
        return FieldDefinitionResource::getUrl('index');
    }

    public function b2bWorkbenchProductsUrl(): string
    {
        return ProductResource::getUrl('b2b');
    }
}
