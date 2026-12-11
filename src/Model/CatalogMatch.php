<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

/**
 * An undescribed bundle's components placed against the catalog, with the two
 * types the catalog gives the bundle.
 */
class CatalogMatch
{
    /**
     * @param LinkedComponent[] $components
     */
    public function __construct(
        public readonly array $components,
        public readonly BundlePriceType $priceType,
        public readonly BundleShipmentType $shipmentType,
    ) {
    }
}
