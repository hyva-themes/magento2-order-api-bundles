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
use Magento\Sales\Model\Order\Item;

/**
 * Sets `is_virtual` on a linked bundle's rows the way the checkout does,
 * whatever the client posted: a component is virtual when its product is,
 * and the bundle row when every component is. Shipments, the order's
 * shippable state and the stock code read the flag off the rows, so a
 * virtual part stored as shippable was shipped and restocked.
 *
 * Each component's product is read by its product id. A component whose
 * product the catalog no longer holds keeps what was posted, and so does the
 * bundle row unless another component is shippable.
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
        $bundleIsVirtual = null;
        if (in_array(false, array_column($known, 1), true)) {
            $bundleIsVirtual = false;
        } elseif ($known !== [] && count($known) === count($flags)) {
            $bundleIsVirtual = true;
        }
        return static function () use ($bundle, $known, $bundleIsVirtual): void {
            foreach ($known as [$component, $isVirtual]) {
                $component->setIsVirtual($isVirtual ? 1 : 0);
            }
            if ($bundleIsVirtual !== null) {
                $bundle->setIsVirtual($bundleIsVirtual ? 1 : 0);
            }
        };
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
