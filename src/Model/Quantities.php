<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Item;

/**
 * A component's quantity per bundle, read off the rows: the component's ordered
 * quantity over the bundle's. Decimals are kept.
 */
class Quantities
{
    private const TOLERANCE = 0.0001;

    /**
     * @throws LocalizedException when either row orders nothing
     */
    public static function perBundle(Item $bundle, Item $component): float
    {
        $bundles = (float) $bundle->getQtyOrdered();
        if ($bundles <= 0) {
            throw new LocalizedException(__('The bundle "%1" is ordered in quantity %2.', $bundle->getSku(), $bundles));
        }
        $ordered = (float) $component->getQtyOrdered();
        if ($ordered <= 0) {
            throw new LocalizedException(__(
                'The line "%1" of the bundle "%2" is ordered in quantity %3.',
                $component->getSku(),
                $bundle->getSku(),
                $ordered,
            ));
        }
        return $ordered / $bundles;
    }

    public static function same(float $one, float $other): bool
    {
        return abs($one - $other) < self::TOLERANCE;
    }
}
