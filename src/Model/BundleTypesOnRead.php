<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Catalog\Model\Product\Type as ProductType;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;

/**
 * Puts a stored bundle's price type and shipment type on its bundle row's
 * extension attributes, as `bundle_price_type` and `bundle_shipment_type`, so
 * a client reading the order doesn't have to work them out. They come from
 * the bundle row's stored `product_calculations` and `shipment_type`, whichever
 * way the order was placed; a bundle row that stores neither gets nothing.
 */
class BundleTypesOnRead
{
    public function fill(OrderInterface $order): void
    {
        foreach ($order->getItems() ?? [] as $item) {
            if (!$item instanceof Item || $item->getProductType() !== ProductType::TYPE_BUNDLE) {
                continue;
            }
            $extension = $item->getExtensionAttributes();
            if ($extension === null) {
                continue;
            }
            $options = $item->getProductOptions() ?: [];
            $priceType = $this->priceType($options['product_calculations'] ?? null);
            if ($priceType !== null) {
                $extension->setBundlePriceType($priceType->value);
            }
            $shipmentType = $this->shipmentType($options['shipment_type'] ?? null);
            if ($shipmentType !== null) {
                $extension->setBundleShipmentType($shipmentType->value);
            }
        }
    }

    private function priceType(mixed $productCalculations): ?BundlePriceType
    {
        if (!is_numeric($productCalculations)) {
            return null;
        }
        foreach (BundlePriceType::cases() as $priceType) {
            if ($priceType->productCalculations() === (int) $productCalculations) {
                return $priceType;
            }
        }
        return null;
    }

    private function shipmentType(mixed $shipmentType): ?BundleShipmentType
    {
        if (!is_numeric($shipmentType)) {
            return null;
        }
        foreach (BundleShipmentType::cases() as $type) {
            if ($type->shipmentType() === (int) $shipmentType) {
                return $type;
            }
        }
        return null;
    }
}
