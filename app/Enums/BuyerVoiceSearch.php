<?php

namespace App\Enums;

/** What the search service was asked for. */
enum BuyerVoiceSearch: string
{
    case Name = 'name';
    /** Finds the very product where shops of the country give barcodes, and random goods where they do not. */
    case Barcode = 'barcode';
}
