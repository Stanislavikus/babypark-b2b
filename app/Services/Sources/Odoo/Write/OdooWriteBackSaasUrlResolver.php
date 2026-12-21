<?php

namespace App\Services\Sources\Odoo\Write;

use App\Filament\Resources\ProductResource;
use App\Models\Product;

class OdooWriteBackSaasUrlResolver
{
    public function absoluteProductViewUrl(Product $product): ?string
    {
        try {
            return ProductResource::getUrl('view', ['record' => $product], panel: 'admin', absolute: true);
        } catch (\Throwable) {
            return null;
        }
    }
}
