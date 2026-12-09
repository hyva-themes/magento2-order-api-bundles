<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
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

    public static function fromCatalog(int $shipmentType): self
    {
        return $shipmentType === AbstractType::SHIPMENT_SEPARATELY ? self::Separately : self::Together;
    }

    /**
     * The bundle row's `shipment_type`, which shipments read.
     */
    public function shipmentType(): int
    {
        return $this === self::Separately ? AbstractType::SHIPMENT_SEPARATELY : AbstractType::SHIPMENT_TOGETHER;
    }
}
