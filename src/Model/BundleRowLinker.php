<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Closure;
use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Magento\Catalog\Model\Product\Type as ProductType;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;

/**
 * Links the components of a bundle posted through the order API to their bundle
 * row, so the order is stored the way the checkout stores one.
 *
 * Magento's webapi turns a component's `parent_item` into a copy that is not on
 * the order, and core then saves the component with no parent. A row needs
 * linking exactly when its `parent_item` is such a copy and the row is not
 * stored: it has no item id, and the copy names no row of this order by item
 * id. So the decision rests on the rows, not on whether the order has an id.
 * An order loaded from the database, an order read over the API and posted
 * back with its item ids, a checkout order, and an order already linked by an
 * earlier attempt at the same save are left as they are. So are the child of
 * a configurable and a bundle row no component names. A new row that names a
 * stored bundle row is refused, whether by sku, by the item id its copy
 * carries or by its `parent_item_id`.
 *
 * A bundle whose rows carry a description is linked from it alone; one that
 * carries none is linked against the catalog, and a type its bundle row
 * states has to be the catalog's. Either way each linked row's `is_virtual`
 * is the one the checkout gives it (`VirtualRows`).
 */
class BundleRowLinker
{
    public function __construct(
        private readonly ChosenSelectionsReader $chosenSelectionsReader,
        private readonly BundleDescriptionReader $descriptionReader,
        private readonly DescribedComponents $describedComponents,
        private readonly CatalogComponents $catalogComponents,
        private readonly CheckoutOptions $checkoutOptions,
        private readonly VirtualRows $virtualRows,
        private readonly StoredRows $storedRows,
    ) {
    }

    /**
     * @throws BundleRefusedException when a bundle on the order cannot be linked as posted
     */
    public function link(OrderInterface $order): void
    {
        $items = array_values(array_filter($order->getItems() ?? [], static fn ($item): bool => $item instanceof Item));
        $onTheOrder = [];
        foreach ($items as $item) {
            $onTheOrder[spl_object_id($item)] = true;
        }
        $grouped = $this->componentsByBundle($items, $onTheOrder);
        $this->refuseNewRowsUnderStoredBundles($order, $items, $onTheOrder, $grouped);
        $baseToOrderRate = $this->baseToOrderRate($order);
        // Every bundle is placed before any is written, so a refusal leaves the whole order as it arrived.
        $writes = [];
        foreach ($grouped as ['bundle' => $bundle, 'components' => $components]) {
            $writes[] = $this->place($bundle, $components, $baseToOrderRate);
        }
        foreach ($writes as $write) {
            $write();
        }
    }

    // The rate the order was posted with; an order that states none is in its base currency.
    private function baseToOrderRate(OrderInterface $order): float
    {
        $rate = (float) $order->getBaseToOrderRate();
        return $rate > 0 ? $rate : 1.0;
    }

    /**
     * @param Item[] $components
     * @throws BundleRefusedException
     */
    private function place(Item $bundle, array $components, float $baseToOrderRate): Closure
    {
        $chosen = $this->chosenSelectionsReader->read($bundle);
        $description = $this->descriptionReader->read($bundle, $components);
        if ($description !== null) {
            $linked = $this->describedComponents->place($bundle, $components, $description, $chosen);
            $writeVirtual = $this->virtualRows->read($bundle, $components);
            return function () use ($bundle, $linked, $description, $chosen, $writeVirtual): void {
                $this->checkoutOptions->write($bundle, $linked, $description->priceType, $description->shipmentType, $chosen);
                $writeVirtual();
            };
        }
        $match = $this->catalogComponents->place($bundle, $components, $chosen, $baseToOrderRate);
        $this->descriptionReader->refuseOtherTypes($bundle, $match->priceType, $match->shipmentType);
        $writeVirtual = $this->virtualRows->read($bundle, $components);
        return function () use ($bundle, $match, $chosen, $writeVirtual): void {
            $this->checkoutOptions->write($bundle, $match->components, $match->priceType, $match->shipmentType, $chosen);
            $writeVirtual();
        };
    }

    /**
     * The components that need linking, under the bundle row each names: the nearest bundle row before it
     * with the sku its `parent_item` carries.
     *
     * @param Item[] $items
     * @param array<int, true> $onTheOrder the rows of the order, by `spl_object_id`
     * @return array<int, array{bundle: Item, components: Item[]}> by `spl_object_id` of the bundle row
     * @throws BundleRefusedException when a component names a bundle that is not on the order before it, or names
     *     a stored one by sku
     */
    private function componentsByBundle(array $items, array $onTheOrder): array
    {
        $storedIds = [];
        foreach ($items as $item) {
            if ((int) $item->getItemId() > 0) {
                $storedIds[(int) $item->getItemId()] = true;
            }
        }
        $linkedAlready = $this->rowsSomeRowPointsAt($items, $onTheOrder);
        // A new component that names a stored bundle row by sku is refused: linking it would rewrite the options
        // the bundle row was stored with. That holds whether or not stored rows point at the bundle row.
        // The nearest bundle row so far by sku; null where that row is stored.
        $bundleBySku = [];
        $grouped = [];
        foreach ($items as $item) {
            $namedParent = $item->getParentItem();
            if ($namedParent === null) {
                $isStoredRow = (int) $item->getItemId() > 0;
                if ($item->getProductType() === ProductType::TYPE_BUNDLE && ($isStoredRow || !isset($linkedAlready[spl_object_id($item)]))) {
                    $bundleBySku[(string) $item->getSku()] = $isStoredRow ? null : $item;
                }
                continue;
            }
            if (isset($onTheOrder[spl_object_id($namedParent)]) || $this->isStored($item, $namedParent, $storedIds)) {
                continue;
            }
            $bundle = $bundleBySku[(string) $namedParent->getSku()] ?? null;
            if ($bundle === null) {
                if ($namedParent->getProductType() !== ProductType::TYPE_BUNDLE) {
                    continue;
                }
                if (array_key_exists((string) $namedParent->getSku(), $bundleBySku)) {
                    throw new BundleRefusedException(RefusalReason::BundleRowStored, __(
                        'The line "%1" names the bundle "%2" by sku, but that bundle row is already stored and cannot take a new line; send the line with a new bundle row.',
                        $item->getSku(),
                        $namedParent->getSku(),
                    ));
                }
                throw new BundleRefusedException(RefusalReason::BundleNotOnOrder, __(
                    'The line "%1" names the bundle "%2", which is not on the order before it.',
                    $item->getSku(),
                    $namedParent->getSku(),
                ));
            }
            $grouped[spl_object_id($bundle)]['bundle'] = $bundle;
            $grouped[spl_object_id($bundle)]['components'][] = $item;
        }
        return $grouped;
    }

    /**
     * A row with an item id is stored, and keeps the product options it was stored with, whatever the catalog
     * says now. A row whose `parent_item` copy carries the item id of a row on this order is not linked
     * either: an order read over the API and posted back has both marks, and a new row named that way is
     * checked by refuseNewRowsUnderStoredBundles(). A posted `parent_item_id` proves nothing, since core
     * overwrites it from the copy at save, and neither does a copy's item id that no row of this order has.
     *
     * @param array<int, true> $storedIds the item ids of the rows on this order
     */
    private function isStored(Item $component, Item $namedParent, array $storedIds): bool
    {
        return (int) $component->getItemId() > 0
            || isset($storedIds[(int) $namedParent->getItemId()]);
    }

    /**
     * Refuses a new row that names a stored bundle row by item id, through its `parent_item` copy or, without
     * one, its `parent_item_id`, and that is not linked to a new bundle row of this order. Core would store it
     * under the stored row without the selection attributes a component has, and the bundle row's options
     * would not name it. A new row under any other stored row is left to core.
     *
     * @param Item[] $items
     * @param array<int, true> $onTheOrder the rows of the order, by `spl_object_id`
     * @param array<int, array{bundle: Item, components: Item[]}> $grouped the components being linked
     * @throws BundleRefusedException when a new row names a stored bundle row
     */
    private function refuseNewRowsUnderStoredBundles(OrderInterface $order, array $items, array $onTheOrder, array $grouped): void
    {
        $linking = [];
        foreach ($grouped as ['components' => $components]) {
            foreach ($components as $component) {
                $linking[spl_object_id($component)] = true;
            }
        }
        $namingStoredRows = [];
        foreach ($items as $item) {
            if ((int) $item->getItemId() > 0 || isset($linking[spl_object_id($item)])) {
                continue;
            }
            $namedParent = $item->getParentItem();
            if ($namedParent !== null && isset($onTheOrder[spl_object_id($namedParent)])) {
                continue;
            }
            $parentId = $namedParent !== null ? (int) $namedParent->getItemId() : (int) $item->getParentItemId();
            if ($parentId > 0) {
                $namingStoredRows[] = [$item, $parentId];
            }
        }
        if ($namingStoredRows === []) {
            return;
        }
        $stored = $this->storedRows->read(array_column($namingStoredRows, 1));
        foreach ($namingStoredRows as [$item, $parentId]) {
            $row = $stored[$parentId] ?? null;
            if ($row === null || $row['product_type'] !== ProductType::TYPE_BUNDLE) {
                continue;
            }
            if ($row['order_id'] !== (int) $order->getEntityId()) {
                throw new BundleRefusedException(RefusalReason::BundleNotOnOrder, __(
                    'The line "%1" names the stored bundle row %2, which is not on this order.',
                    $item->getSku(),
                    (string) $parentId,
                ));
            }
            throw new BundleRefusedException(RefusalReason::BundleRowStored, __(
                'The line "%1" names the bundle row %2 by item id, but that bundle row is already stored and cannot take a new line; send the line with a new bundle row.',
                $item->getSku(),
                (string) $parentId,
            ));
        }
    }

    /**
     * Rows another row of the order already points at: linked where the order was built, by the checkout or
     * by an earlier attempt at this save.
     *
     * @param Item[] $items
     * @param array<int, true> $onTheOrder
     * @return array<int, true> by `spl_object_id`
     */
    private function rowsSomeRowPointsAt(array $items, array $onTheOrder): array
    {
        $pointedAt = [];
        foreach ($items as $item) {
            $namedParent = $item->getParentItem();
            if ($namedParent !== null && isset($onTheOrder[spl_object_id($namedParent)])) {
                $pointedAt[spl_object_id($namedParent)] = true;
            }
        }
        return $pointedAt;
    }
}
