<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

/**
 * The order-item extension attributes that make up a bundle description.
 * The backing values are the attribute codes on the wire.
 */
enum DescriptionAttribute: string
{
    case PriceType = 'bundle_price_type';
    case ShipmentType = 'bundle_shipment_type';
    case OptionId = 'bundle_option_id';
    case OptionTitle = 'bundle_option_title';
    case SelectionId = 'bundle_selection_id';
    case SelectionPrice = 'bundle_selection_price';

    public function isOnBundleRow(): bool
    {
        return $this === self::PriceType || $this === self::ShipmentType;
    }

    /**
     * The getter Magento generates on the order item's extension object.
     */
    public function getter(): string
    {
        return 'get' . str_replace('_', '', ucwords($this->value, '_'));
    }

    /**
     * @return self[]
     */
    public static function onBundleRow(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $case): bool => $case->isOnBundleRow()));
    }

    /**
     * @return self[]
     */
    public static function onComponent(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $case): bool => !$case->isOnBundleRow()));
    }
}
