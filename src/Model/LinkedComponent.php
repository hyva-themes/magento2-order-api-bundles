<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Sales\Model\Order\Item;

/**
 * One component placed in its bundle: the option and selection it is, and
 * what the bundle's options show for it.
 */
class LinkedComponent
{
    /**
     * @param string $optionTitle the label the bundle's options show for the option
     * @param string $selectionTitle the name the bundle's options show for the selection
     * @param float $unitPrice the selection's unit price as the bundle's options list it
     */
    public function __construct(
        public readonly Item $item,
        public readonly int $optionId,
        public readonly string $optionTitle,
        public readonly int $selectionId,
        public readonly string $selectionTitle,
        public readonly float $unitPrice,
        public readonly float $qtyPerBundle,
    ) {
    }
}
