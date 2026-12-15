<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Magento\Sales\Model\Order\Item;

/**
 * A component's quantity per bundle, read off the rows: the component's ordered
 * quantity over the bundle's.
 *
 * Magento stores it with 4 decimals, and invoices, shipments and stock multiply
 * it by the bundles they name, then cut the result to a whole number unless the
 * component row has `is_qty_decimal`. So the quantity per bundle has to be
 * whole for such a row, and for any row it has to give back the row's quantity
 * once stored.
 */
class Quantities
{
    private const TOLERANCE = 0.0001;
    private const STORED_DECIMALS = 4;

    /**
     * @throws BundleRefusedException when either row orders nothing, or the quantity per bundle cannot be stored
     */
    public function perBundle(Item $bundle, Item $component): float
    {
        $bundles = (float) $bundle->getQtyOrdered();
        if ($bundles <= 0) {
            throw new BundleRefusedException(RefusalReason::BundleQtyNotPositive, __('The bundle "%1" is ordered in quantity %2.', $bundle->getSku(), $bundles));
        }
        $ordered = (float) $component->getQtyOrdered();
        if ($ordered <= 0) {
            throw new BundleRefusedException(RefusalReason::LineQtyNotPositive, __(
                'The line "%1" of the bundle "%2" is ordered in quantity %3.',
                $component->getSku(),
                $bundle->getSku(),
                $ordered,
            ));
        }
        $perBundle = round($ordered / $bundles, self::STORED_DECIMALS);
        if (round($perBundle * $bundles, self::STORED_DECIMALS) !== round($ordered, self::STORED_DECIMALS)) {
            throw new BundleRefusedException(RefusalReason::QtyPerBundleTooPrecise, __(
                'The line "%1" sells %2 for %3 bundles of "%4", which is not a quantity per bundle of at most %5 decimals.',
                $component->getSku(),
                $ordered,
                $bundles,
                $bundle->getSku(),
                self::STORED_DECIMALS,
            ));
        }
        if (!$component->getIsQtyDecimal() && floor($perBundle) !== $perBundle) {
            throw new BundleRefusedException(RefusalReason::QtyPerBundleNotWhole, __(
                'The line "%1" sells %2 per bundle of "%3". Send a whole number per bundle, or set is_qty_decimal on the line.',
                $component->getSku(),
                $perBundle,
                $bundle->getSku(),
            ));
        }
        return $perBundle;
    }

    public function same(float $one, float $other): bool
    {
        return abs($one - $other) < self::TOLERANCE;
    }
}
