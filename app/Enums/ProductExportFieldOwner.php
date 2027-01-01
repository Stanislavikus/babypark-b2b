<?php

namespace App\Enums;

enum ProductExportFieldOwner: string
{
    case Platform = 'platform';
    case Source = 'source';
    case None = 'none';

    public function platformWrites(): bool
    {
        return $this === self::Platform;
    }
}
