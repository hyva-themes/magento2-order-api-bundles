<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Plugin;

use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Hyva\OrderApiBundles\Model\BundleRowLinker;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Links a posted bundle's rows before the order repository saves the order.
 */
class LinkBundleRowsPlugin
{
    public function __construct(
        private readonly BundleRowLinker $linker,
    ) {
    }

    /**
     * @return array{0: OrderInterface}
     * @throws BundleRefusedException when a bundle on the order cannot be linked as posted
     */
    public function beforeSave(OrderRepositoryInterface $subject, OrderInterface $order): array
    {
        $this->linker->link($order);
        return [$order];
    }
}
