<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Sales\Model\Order\Item;

/**
 * What a client says one bundle on the order is: its two types, and the
 * option and selection of every component.
 */
class BundleDescription
{
    /**
     * @param array<int, ComponentDescription> $components by `spl_object_id` of the component's order item
     */
    public function __construct(
        public readonly BundlePriceType $priceType,
        public readonly BundleShipmentType $shipmentType,
        private readonly array $components,
    ) {
    }

    public function of(Item $component): ComponentDescription
    {
        return $this->components[spl_object_id($component)];
    }
}
