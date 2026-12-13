<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Concerns\HasMarginFormatToggle;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\FieldDefinitionResource;
use App\Filament\Resources\ProductResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

class ListB2bProducts extends ListRecords
{
    use HasMarginFormatToggle;

    protected static string $resource = ProductResource::class;

    protected static ?string $navigationLabel = null;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.resources.product-resource.pages.list-b2b-products';

    public function table(Table $table): Table
    {
        return ProductResource::configureB2bProductsTable($table);
    }

    public function getTitle(): string|Htmlable
    {
        return __('products.pages.b2b.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('products.pages.b2b.subheading');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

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
}
