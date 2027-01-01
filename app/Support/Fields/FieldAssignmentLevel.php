<?php

namespace App\Support\Fields;

use App\Enums\FieldObjectType;

enum FieldAssignmentLevel: string
{
    case Product = 'product';
    case ProductVariant = 'product_variant';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Product => 'Товар',
            self::ProductVariant => 'Варіант',
            self::Both => 'Обидва',
        };
    }

    /**
     * @return list<FieldObjectType>
     */
    public function objectTypes(): array
    {
        return match ($this) {
            self::Product => [FieldObjectType::Product],
            self::ProductVariant => [FieldObjectType::ProductVariant],
            self::Both => [FieldObjectType::Product, FieldObjectType::ProductVariant],
        };
    }
}
