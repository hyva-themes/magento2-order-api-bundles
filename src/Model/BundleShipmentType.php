<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Catalog\Model\Product\Type\AbstractType;

/**
 * Which rows a shipment names: the bundle row (together) or the components
 * (separately). The backing values are what a client sends in
 * `bundle_shipment_type`.
 */
enum BundleShipmentType: string
{
    case Together = 'together';
    case Separately = 'separately';

    /**
     * The bundle row's `shipment_type`, which shipments read.
     */
    public function shipmentType(): int
    {
        return $this === self::Separately ? AbstractType::SHIPMENT_SEPARATELY : AbstractType::SHIPMENT_TOGETHER;
    }

    /**
     * The type a bundle row's stored `shipment_type` names; null for a value that names none.
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- an enum cannot be intercepted
    public static function fromShipmentType(mixed $stored): ?self
    {
        if (!is_numeric($stored)) {
            return null;
        }
        foreach (self::cases() as $type) {
            if ($type->shipmentType() === (int) $stored) {
                return $type;
            }
        }
        return null;
    }

    /**
     * The type of a bundle product, from its `shipment_type` attribute: separately, or else together.
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- an enum cannot be intercepted
    public static function ofProduct(mixed $shipmentType): self
    {
        return self::fromShipmentType($shipmentType) ?? self::Together;
    }
}
