<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Concerns\HasMarginFormatToggle;
use App\Filament\Concerns\InteractsWithB2bWorkbenchShell;
use App\Filament\Resources\ProductResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

class ListB2bProducts extends ListRecords
{
    use HasMarginFormatToggle;
    use InteractsWithB2bWorkbenchShell;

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
}
