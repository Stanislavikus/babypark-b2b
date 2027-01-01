<?php

namespace App\Enums;

/** How new products enter a channel. */
enum ProductChannelIntakeMode: string
{
    case Manual = 'manual';
    case All = 'all';
    case Conditions = 'conditions';

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(static fn (self $mode): array => [
                $mode->value => __('product_channels.workbench.new_products.modes.'.$mode->value),
            ])
            ->all();
    }
}
