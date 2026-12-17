<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Closure;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;

/**
 * Sets `is_virtual` the way the checkout does, whatever the client posted: a
 * component of a linked bundle is virtual when its product is, the bundle row
 * when every component is, and a new order when every row that is not under
 * another is. Shipments, the order's shippable state and the stock code read
 * the flags, so a virtual part stored as shippable was shipped and restocked,
 * and an order flagged virtual with a shippable row could not be shipped.
 *
 * Each component's product is read by its product id. A component whose
 * product the catalog no longer holds keeps what was posted, and counts as
 * posted for its bundle row.
 */
class VirtualRows
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
    ) {
    }

    /**
     * Reads the components' products and returns what writes the flags, so nothing is written before
     * every bundle on the order is placed.
     *
     * @param Item[] $components
     */
    public function read(Item $bundle, array $components): Closure
    {
        $flags = [];
        foreach ($components as $component) {
            $flags[] = [$component, $this->isVirtual($component)];
        }
        $known = array_filter($flags, static fn (array $flag): bool => $flag[1] !== null);
        $effective = array_map(static fn (array $flag): bool => $flag[1] ?? (bool) $flag[0]->getIsVirtual(), $flags);
        $bundleIsVirtual = $effective !== [] && !in_array(false, $effective, true);
        return static function () use ($bundle, $known, $bundleIsVirtual): void {
            foreach ($known as [$component, $isVirtual]) {
                $component->setIsVirtual($isVirtual ? 1 : 0);
            }
            $bundle->setIsVirtual($bundleIsVirtual ? 1 : 0);
        };
    }

    /**
     * Sets a new order's `is_virtual` from its rows, as the checkout sets it from its cart: virtual when every row
     * that is not under another row is. An order that is stored, has no such row, or has one that does not say
     * whether it is virtual keeps what was posted.
     *
     * @param Item[] $items the order's rows, with their flags as they are saved
     */
    public function setOnOrder(OrderInterface $order, array $items): void
    {
        if ($order->getEntityId()) {
            return;
        }
        $flags = [];
        foreach ($items as $item) {
            if ($item->getParentItem() !== null || (int) $item->getParentItemId() > 0) {
                continue;
            }
            $flag = $item->getIsVirtual();
            if ($flag === null || $flag === '') {
                return;
            }
            $flags[] = (bool) $flag;
        }
        if ($flags !== []) {
            $order->setIsVirtual(in_array(false, $flags, true) ? 0 : 1);
        }
    }

    /**
     * @return bool|null null when the catalog holds no product under the row's product id
     */
    private function isVirtual(Item $component): ?bool
    {
        try {
            $product = $this->productRepository->getById((int) $component->getProductId(), false, (int) $component->getStoreId());
        } catch (NoSuchEntityException) {
            return null;
        }
        return $product instanceof Product ? (bool) $product->isVirtual() : null;
    }
}
