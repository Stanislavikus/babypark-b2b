<?php

namespace App\Services\Catalog\Exceptions;

use RuntimeException;

final class MagentoTestAttributeFillException extends RuntimeException
{
    public static function noProductsMatched(): self
    {
        return new self('No products matched the requested Magento attribute set and SKU prefix.');
    }
}
