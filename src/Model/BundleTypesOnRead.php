<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Closure;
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
            $priceType = $this->typeStored(
                $options['product_calculations'] ?? null,
                BundlePriceType::cases(),
                static fn (BundlePriceType $type): int => $type->productCalculations(),
            );
            if ($priceType !== null) {
                $extension->setBundlePriceType($priceType->value);
            }
            $shipmentType = $this->typeStored(
                $options['shipment_type'] ?? null,
                BundleShipmentType::cases(),
                static fn (BundleShipmentType $type): int => $type->shipmentType(),
            );
            if ($shipmentType !== null) {
                $extension->setBundleShipmentType($shipmentType->value);
            }
        }
    }

    /**
     * The type whose stored value is the one the bundle row keeps, if any.
     *
     * @param BundlePriceType[]|BundleShipmentType[] $types
     * @param Closure(BundlePriceType|BundleShipmentType): int $storedValue
     */
    private function typeStored(mixed $stored, array $types, Closure $storedValue): BundlePriceType|BundleShipmentType|null
    {
        if (!is_numeric($stored)) {
            return null;
        }
        foreach ($types as $type) {
            if ($storedValue($type) === (int) $stored) {
                return $type;
            }
        }
        return null;
    }
}
