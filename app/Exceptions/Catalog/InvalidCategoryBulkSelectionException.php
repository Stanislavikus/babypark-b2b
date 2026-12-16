<?php

namespace App\Exceptions\Catalog;

use RuntimeException;

class InvalidCategoryBulkSelectionException extends RuntimeException
{
    public const REASON_EMPTY_PRODUCTS = 'empty_products';

    public const REASON_CATEGORY_REQUIRED = 'category_required';

    public const REASON_CATEGORY_NOT_FOUND = 'category_not_found';

    public const REASON_CATEGORY_INACTIVE = 'category_inactive';

    public const REASON_CATEGORY_CROSS_WORKSPACE = 'category_cross_workspace';

    public function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function emptyProducts(): self
    {
        return new self(
            self::REASON_EMPTY_PRODUCTS,
            __('products.bulk.b2b_category.errors.empty_products'),
        );
    }

    public static function categoryRequired(): self
    {
        return new self(
            self::REASON_CATEGORY_REQUIRED,
            __('products.bulk.b2b_category.errors.category_required'),
        );
    }

    public static function categoryNotFound(int $categoryId): self
    {
        return new self(
            self::REASON_CATEGORY_NOT_FOUND,
            __('products.bulk.b2b_category.errors.category_not_found', ['id' => $categoryId]),
        );
    }

    public static function categoryInactive(int $categoryId): self
    {
        return new self(
            self::REASON_CATEGORY_INACTIVE,
            __('products.bulk.b2b_category.errors.category_inactive', ['id' => $categoryId]),
        );
    }

    public static function categoryCrossWorkspace(int $categoryId): self
    {
        return new self(
            self::REASON_CATEGORY_CROSS_WORKSPACE,
            __('products.bulk.b2b_category.errors.category_cross_workspace', ['id' => $categoryId]),
        );
    }
}
