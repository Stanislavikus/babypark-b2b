<?php

namespace App\Support\Catalog\Exceptions;

use RuntimeException;

final class ProductVariantIdentityException extends RuntimeException
{
    public static function duplicateSku(string $sku): self
    {
        return new self('SKU «'.$sku.'» уже використовується іншим товаром або варіантом у цьому workspace.');
    }

    public static function sourceOwned(): self
    {
        return new self('Для товару з джерелом 1С SKU та GTIN варіанта змінювати не можна.');
    }

    public static function skuTooLong(): self
    {
        return new self('SKU не може бути довшим за 255 символів.');
    }

    public static function gtinTooLong(): self
    {
        return new self('GTIN / EAN не може бути довшим за 255 символів.');
    }
}
