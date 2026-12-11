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
 * One component placed in its bundle: the option and selection it is, and
 * what the bundle's options show for it.
 *
 * `optionTitle` and `selectionTitle` are the label and name the bundle row's
 * `bundle_options` show. `unitPrice` is the selection's unit price as the
 * component's `bundle_selection_attributes` keep it; `listedUnitPrice` is the
 * same price in the order's currency, as the bundle row's `bundle_options`
 * list it. The two differ only for a fixed-price bundle priced from the
 * catalog, whose prices are in the base currency.
 */
class LinkedComponent
{
    public function __construct(
        public readonly Item $item,
        public readonly int $optionId,
        public readonly string $optionTitle,
        public readonly int $selectionId,
        public readonly string $selectionTitle,
        public readonly float $unitPrice,
        public readonly float $listedUnitPrice,
        public readonly float $qtyPerBundle,
    ) {
    }
}
