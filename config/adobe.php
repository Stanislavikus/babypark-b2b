<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Magento product create — technical price (source-owned catalog price)
    |--------------------------------------------------------------------------
    |
    | Magento rejects POST /V1/products without a price attribute. When export
    | price is owned by the upstream source (e.g. Odoo), the platform sends this
    | technical value on create; real storefront price is set by Odoo → Magento sync.
    |
    */

    'magento_create_technical_price' => (float) env('ADOBE_MAGENTO_CREATE_TECHNICAL_PRICE', 0.0),

];
