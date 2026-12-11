<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Plugin;

use Hyva\OrderApiBundles\Model\BundleTypesOnRead;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Adds each bundle's price type and shipment type to the orders the order
 * repository reads: `GET /V1/orders/{id}` and `GET /V1/orders`.
 */
class AddBundleTypesPlugin
{
    public function __construct(
        private readonly BundleTypesOnRead $bundleTypes,
    ) {
    }

    public function afterGet(OrderRepositoryInterface $subject, OrderInterface $order): OrderInterface
    {
        $this->bundleTypes->fill($order);
        return $order;
    }

    public function afterGetList(OrderRepositoryInterface $subject, OrderSearchResultInterface $result): OrderSearchResultInterface
    {
        foreach ($result->getItems() as $order) {
            $this->bundleTypes->fill($order);
        }
        return $result;
    }
}
