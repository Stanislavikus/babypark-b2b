<?php

namespace App\Enums;

enum DataSourceType: string
{
    case Platform = 'platform';
    case Onec = 'onec';
    case Odoo = 'odoo';
    case File = 'file';
}
