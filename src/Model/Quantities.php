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
 * Magento stores quantities with 4 decimals, and invoices, shipments and stock
 * multiply the quantity per bundle by the bundles they name, then cut the result
 * to a whole number unless the row has `is_qty_decimal`. So every quantity is
 * taken at those 4 decimals and compared as a whole number of ten-thousandths,
 * never as a float: the quantity per bundle has to be above 0 there, whole for
 * a component without `is_qty_decimal`, and give back the component's quantity
 * exactly once stored. A bundle row without `is_qty_decimal` is ordered in whole
 * bundles.
 */
class Quantities
{
    private const STORED_DECIMALS = 4;
    private const SCALE = 10000;

    /**
     * @throws BundleRefusedException when either row orders nothing, the bundle row orders part of a bundle it is
     *     not sold in, or the quantity per bundle cannot be stored
     */
    public function perBundle(Item $bundle, Item $component): float
    {
        $bundles = (float) $bundle->getQtyOrdered();
        $scaledBundles = $this->scaled($bundles);
        if ($scaledBundles <= 0) {
            throw new BundleRefusedException(RefusalReason::BundleQtyNotPositive, __('The bundle "%1" is ordered in quantity %2.', $bundle->getSku(), $bundles));
        }
        if (!$bundle->getIsQtyDecimal() && $scaledBundles % self::SCALE !== 0) {
            throw new BundleRefusedException(RefusalReason::BundleQtyNotWhole, __(
                'The bundle "%1" is ordered in quantity %2. Send a whole number of bundles, or set is_qty_decimal on the bundle row.',
                $bundle->getSku(),
                $bundles,
            ));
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
        $scaledOrdered = $this->scaled($ordered);
        if ($scaledOrdered <= 0) {
            throw new BundleRefusedException(RefusalReason::QtyPerBundleNotPositive, __(
                'The line "%1" of the bundle "%2" is ordered in quantity %3, which is 0 at %4 decimals.',
                $component->getSku(),
                $bundle->getSku(),
                $ordered,
                self::STORED_DECIMALS,
            ));
        }
        if (($scaledOrdered * self::SCALE) % $scaledBundles !== 0) {
            throw new BundleRefusedException(RefusalReason::QtyPerBundleTooPrecise, __(
                'The line "%1" sells %2 for %3 bundles of "%4", which is not a quantity per bundle of at most %5 decimals.',
                $component->getSku(),
                $ordered,
                $bundles,
                $bundle->getSku(),
                self::STORED_DECIMALS,
            ));
        }
        $scaledPerBundle = intdiv($scaledOrdered * self::SCALE, $scaledBundles);
        $perBundle = $scaledPerBundle / self::SCALE;
        if (!$component->getIsQtyDecimal() && $scaledPerBundle % self::SCALE !== 0) {
            throw new BundleRefusedException(RefusalReason::QtyPerBundleNotWhole, __(
                'The line "%1" sells %2 per bundle of "%3". Send a whole number per bundle, or set is_qty_decimal on the line.',
                $component->getSku(),
                $perBundle,
                $bundle->getSku(),
            ));
        }
        return (float) $perBundle;
    }

    /**
     * Whether two quantities are the same at the 4 decimals Magento stores.
     */
    public function same(float $one, float $other): bool
    {
        return $this->scaled($one) === $this->scaled($other);
    }

    /**
     * The quantity as a whole number of ten-thousandths, rounded as Magento stores it.
     */
    private function scaled(float $qty): int
    {
        return (int) round($qty * self::SCALE);
    }
}
