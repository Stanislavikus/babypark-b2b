<?php

namespace App\Enums;

/** What a problem of a channel product is about. The order is the order of the summary above the table. */
enum ProductChannelProblemKind: string
{
    case Category = 'category';
    case AttributeSet = 'attribute_set';
    case Characteristic = 'characteristic';
    case Photo = 'photo';
    case Content = 'content';
    case Mapping = 'mapping';
    case Other = 'other';

    public function label(): string
    {
        return __('product_channels.workbench.problems.kinds.'.$this->value);
    }
}
